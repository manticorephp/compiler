<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\Block;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayLit;
use Compile\Mir\Spread_;
use Compile\Mir\BoolConst;
use Compile\Mir\MethodCall_;
use Compile\Mir\NewObj;
use Compile\Mir\Clone_;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\StoreProperty;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\StaticCall_;
use Compile\Mir\Break_;
use Compile\Mir\Call;
use Compile\Mir\Closure_;
use Compile\Mir\Invoke_;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Instanceof_;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Concat;
use Compile\Mir\Continue_;
use Compile\Mir\Div;
use Compile\Mir\Echo_;
use Compile\Mir\FloatConst;
use Compile\Mir\FunctionDef;
use Compile\Mir\IncDec;
use Compile\Mir\StaticProp_;
use Compile\Mir\StoreStaticProp_;
use Compile\Mir\StaticLocalDecl_;
use Compile\Mir\Isset_;
use Compile\Mir\Unset_;
use Compile\Mir\ClassName_;
use Compile\Mir\RefAlias_;
use Compile\Mir\RuntimeFeatures;
use Compile\Mir\StringPool;
use Compile\Mir\SsaBuilder;
use Compile\Mir\GeneratorContext;
use Compile\Mir\ControlFlow;
use Compile\Mir\FunctionEmitFrame;
use Compile\Mir\FunctionSignatures;
use Compile\Mir\ArenaContext;
use Compile\Mir\LocalSlots;
use Compile\Mir\RuntimeLibrary;
use Compile\Mir\EmitVisitor;
use Compile\Mir\BitOp;
use Compile\Mir\BitNot_;
use Compile\Mir\MemoryOp_;
use Compile\Mir\Yield_;
use Compile\Mir\Goto_;
use Compile\Mir\Label_;
use Compile\Mir\RefBind_;
use Compile\Mir\RefAddr_;
use Compile\Mir\Throw_;
use Compile\Mir\TryCatch_;
use Compile\Mir\MirCatch;
use Compile\Mir\Ternary;
use Compile\Mir\Switch_;
use Compile\Mir\SwitchArm_;
use Compile\Mir\Match_;
use Compile\Mir\MatchArm_;
use Compile\Mir\If_;
use Compile\Mir\IntConst;
use Compile\Mir\LoadLocal;
use Compile\Mir\Mod;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\NullConst;
use Compile\Mir\Pass;
use Compile\Mir\Return_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StringConst;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\Foreach_;
use Compile\Mir\For_;
use Compile\Mir\DoWhile_;
use Compile\Mir\While_;
use Compile\Runtime\BareHost;
use Compile\Runtime\UnifiedArrayRuntime;
use Codegen\Llvm\Module as LlvmModule;

/**
 * Generators: the resume-function state machine, yields, and the frame words.
 * The frame's live registers are {@see \Compile\Mir\GeneratorContext}.
 *
 * A trait on the one {@see EmitLlvm} host — the split is by concern, so a reader
 * opens the file for the thing they are looking at instead of scrolling one
 * 8k-line class. State stays on the host and its collaborators.
 */
trait EmitLlvmGenerator
{
    /**
     * A generator lowers to TWO functions: a creator `@manticore_<name>`
     * that heap-allocates the frame (storing params + the resume fn ptr) and
     * returns it as the Generator value, and a resume
     * `@manticore_<name>$resume(frame*)` — the state machine. Locals live in
     * the frame (survive suspension); the entry `switch (state)` re-enters at
     * the instruction after the last-executed yield. Returns 1 on a yield, 0
     * when the generator runs to completion.
     */
    private function emitGenerator(FunctionDef $fn): string
    {
        $mangled = '@manticore_' . $this->mangle($fn->name);
        $resume = $mangled . '$resume';

        // Frame slot index per local: params first, then body-assigned vars.
        $locals = [];
        foreach ($fn->params as $p) { $locals[$p->name] = \count($locals); }
        $this->collectGenLocals($fn->body, $locals);
        // a `$v` bound per element is a reference on whichever path reaches the loop, or on none: from creation it
        // points at a frame word of its own.
        /** @var array<string, \Compile\Mir\Type> $bound */
        $bound = [];
        \Compile\Mir\LocalSlots::boundRefTypes($fn->body, $bound);
        foreach ($fn->params as $p) { if ($p->byRef) { unset($bound[$p->name]); } }
        foreach ($bound as $bn => $_) {
            // a `static` / `global` name points at its own cell until bound ({@see leaveGlobalForRef})
            $locals[isset($this->locals->globalBacked[$bn]) ? $bn : '@unb.' . $bn] ??= \count($locals);
        }
        $frameSize = self::GEN_HEADER + 8 * \count($locals);

        // THIS function's ownership facts. The emit frame is shared across
        // functions and a generator never ran the prologue that fills it, so
        // the resume body read the PREVIOUS function's owned-local set: a
        // `$m = new M(); yield $m;` loop never released the `$m` it
        // overwrote, and a name that happened to be owned over there got a
        // release of the wrong flavor here. The prologue's IR is not wanted —
        // the creator zeroes the frame and retains the params below; the
        // resume entry runs on EVERY resume.
        $this->locals->refLocals = [];
        $genParamNames = [];
        foreach ($fn->params as $p) {
            $genParamNames[$p->name] = true;
            if ($p->byRef) { $this->locals->refLocals[$p->name] = true; }
        }
        $this->initOwnSlots($fn->body, $genParamNames);
        // A body local a `&` cell points at (`[&$v]`, a by-ref arg a callee keeps)
        // lives in a reference BOX, as in a plain function: its frame slot holds
        // the box's address from creation on, so every holder — the REF cell,
        // the frame — shares one storage that outlives a scratch slot. The frame
        // never gives its count back: the residual frame-local leak noted below.
        $this->locals->aliasBoxNames = [];
        $this->locals->refCellTargets = [];
        $this->locals->collectRefCellTargets($fn->body);
        $this->locals->refCellTargets = \Compile\Mir\LocalSlots::closeRefCellsOverAliases($fn->body, $this->locals->refCellTargets);
        /** @var array<string, bool> */
        $genBoxed = [];
        foreach ($this->locals->refCellTargets as $rcn => $_) {
            if (!isset($genParamNames[$rcn])) { $genBoxed[$rcn] = true; }
        }

        // ── creator ──
        // A generator CLOSURE composes two frame mechanisms: it is invoked with
        // the closure ABI (`ptr %env` + declared args; captures unpacked from
        // the env struct), but it must allocate a generator frame and seed its
        // locals. Captures + declared params both become frame locals; the
        // captures are loaded from %env, the declared params from %arg.<name>.
        $capCnt = $this->closureCaptures[$fn->name] ?? -1;
        $isClosure = $capCnt >= 0;
        $capIndex = [];   // capture name → env slot index (0-based, +1 in struct)
        for ($pi = 0; $pi < ($isClosure ? $capCnt : 0); $pi = $pi + 1) {
            $capIndex[$fn->params[$pi]->name] = $pi;
        }
        $paramSig = '';
        $first = true;
        if ($isClosure) {
            $paramSig = 'ptr %env';
            $first = false;
            for ($pi = $capCnt; $pi < \count($fn->params); $pi = $pi + 1) {
                $paramSig .= ', i64 %arg.' . $fn->params[$pi]->name;
            }
        } else {
            foreach ($fn->params as $p) {
                if (!$first) { $paramSig .= ', '; }
                $first = false;
                $paramSig .= 'i64 %arg.' . $p->name;
            }
        }
        $defLinkage = $isClosure ? 'internal ' : ($fn->isPrelude ? 'linkonce_odr ' : '');
        $out = 'define ' . $defLinkage . 'i64 ' . $mangled . '(' . $paramSig . ')'
            . ($isClosure ? $this->closureMetaPrefix($fn->name, $capCnt) : '') . " {\nentry:\n";
        // The frame carries the string-style rc header `[cap@-24, len@-16,
        // rc@-8, ...]` (value ptr = base+24) so a Generator is freed on its
        // last reference via the existing string rc helpers (rc@-8, free base =
        // ptr-24). This makes the frame buffer refcounted WITHOUT shifting any
        // gen-field offset (they stay at value+0…). rc starts at 1 (the
        // creator's owned ref). The 24-byte header also makes a generic-rc
        // misroute free the correct base. Inner rc-typed frame locals are not
        // yet dropped — a bounded residual leak (the frame buffer was the O(N)
        // dominant one). MUST match the string header size ({@see
        // __mir_str_alloc}) — the string release computes free base = ptr-24.
        $this->rt->needsStrRc = true;
        $strHdr = \Compile\MemoryAbi::STRING_HEADER_SIZE;
        $base = $this->ssa->allocReg();
        $out .= '  ' . $base . ' = call ptr @__mir_alloc(i64 ' . (string)($frameSize + $strHdr) . ")\n";
        $fr = $this->ssa->allocReg();
        $out .= '  ' . $fr . ' = getelementptr inbounds i8, ptr ' . $base . ", i64 " . (string)$strHdr . "\n";
        // cap@-24 is unused by a frame — stamp the frame's identity there. The
        // rc at -8 is a plain count (a string's is too), so this is the only
        // thing that lets an erased carrier be recognised as a generator
        // ({@see \Compile\MemoryAbi::GENERATOR_TAG_MAGIC}).
        $out .= $this->genStoreAt($fr, -24,
            (string)\Compile\MemoryAbi::GENERATOR_TAG_MAGIC);
        $out .= $this->genStoreAt($fr, -16, '0');                     // len@-16 = 0 (unused)
        $out .= $this->genStoreAt($fr, -8, '1');                      // rc@-8 = 1
        $rp = $this->ssa->allocReg();
        $out .= '  ' . $rp . ' = ptrtoint ptr ' . $resume . " to i64\n";
        $out .= '  store i64 ' . $rp . ', ptr ' . $fr . "\n";        // resume_fn@0
        $out .= $this->genStoreAt($fr, 8, '0');                       // state@8 = 0
        $out .= $this->genStoreAt($fr, 16, '0');                      // current@16 = 0
        $out .= $this->genStoreAt($fr, 24, '0');                      // key@24 = 0
        $out .= $this->genStoreAt($fr, 32, '0');                      // nextkey@32 = 0
        // sent@40: the inbound yield-expression value (cell-typed). Default to a
        // boxed null so an unsent `$x = yield` reads NULL (not raw 0) and
        // var_dump / echo render it correctly; send()/throw() box their arg.
        $this->rt->needsTagged = true;
        $bn = $this->ssa->allocReg();
        $out .= '  ' . $bn . " = call i64 @__manticore_box_null()\n";
        $out .= $this->genStoreAt($fr, 40, $bn);                      // sent@40 = null cell
        $out .= $this->genStoreAt($fr, 48, $bn);                     // retval@48 = null cell
        // env@56: a closure generator holds its own closure for as long as the frame
        // lives — the captures the frame reads are the env's. Borrowed, it had to be
        // kept alive by whoever called it, so no call site could release a closure it
        // owned (`(fn () => yield 1)()`, `($cb ?? $default)()` leaked every env).
        if ($isClosure) {
            $this->rt->needsClosureRc = true;
            $ew = $this->ssa->allocReg();
            $ec = $this->ssa->allocReg();
            $out .= '  ' . $ew . " = ptrtoint ptr %env to i64\n";
            $out .= '  ' . $ec . ' = or i64 ' . $ew . ', ' . (string)\Compile\MemoryAbi::CELL_OBJ . "\n";
            $out .= '  call void @__mir_cell_retain(i64 ' . $ec . ")\n";
            $out .= $this->genStoreAt($fr, 56, $ec);
        } else {
            $out .= $this->genStoreAt($fr, 56, '0');
        }
        $paramNames = [];
        $paramTypeByName = [];
        $paramByRef = [];
        $paramArrayHinted = [];
        foreach ($fn->params as $p) { $paramNames[$p->name] = true; $paramTypeByName[$p->name] = $p->type; $paramByRef[$p->name] = $p->byRef; $paramArrayHinted[$p->name] = $p->arrayHinted; }
        foreach ($locals as $name => $idx) {
            $off = self::GEN_HEADER + 8 * $idx;
            if (isset($capIndex[$name])) {
                // capture: load from env slot (capIndex+1), store into frame.
                $gep = $this->ssa->allocReg();
                $out .= '  ' . $gep . ' = getelementptr inbounds i64, ptr %env, i64 '
                      . (string)($capIndex[$name] + 1) . "\n";
                $cv = $this->ssa->allocReg();
                $out .= '  ' . $cv . ' = load i64, ptr ' . $gep . "\n";
                $out .= $this->genStoreAt($fr, $off, $cv);
                $out .= $this->genParamOwn($fn, $name, $cv);
            } elseif (isset($paramNames[$name])) {
                // A CLOSURE generator's caller (emitInvoke) boxed every scalar
                // arg to a cell — unbox a concrete-scalar param before seeding
                // the frame (the body reads the frame slot as that scalar). A
                // NAMED generator is called via emitCall, which passes a typed
                // scalar raw, so it seeds raw.
                $pt = $paramTypeByName[$name] ?? null;
                if ($isClosure && $pt !== null && $this->isCellScalarParam($pt)) {
                    $this->lastValue = '%arg.' . $name;
                    $this->lastValueType = 'i64';
                    $out .= $this->unboxCellToType($pt);
                    $out .= $this->coerceToI64();
                    $pv = $this->lastValue;
                    $out .= $this->genStoreAt($fr, $off, $pv);
                    $out .= $this->genParamOwn($fn, $name, $pv);
                } elseif (isset($fn->ownGenParams[$name])) {
                    $out .= $this->genStoreAt($fr, $off, '%arg.' . $name);
                    $out .= $this->genParamOwn($fn, $name, '%arg.' . $name);
                } else {
                    $out .= $this->genStoreAt($fr, $off, '%arg.' . $name);
                    // The frame outlives this call and reads the param later, so
                    // it must co-own it: `(new D(5))->it()` freed the receiver
                    // before the first resume and `$this->n` read 0 (symfony
                    // Finder's `new LazyIterator(fn …)` yielded no files). A param
                    // {@see OwnershipFlow} does not track (the arm above takes the
                    // ones it does) is never dropped: a bounded leak, never a UAF.
                    $fl = $pt !== null ? $this->discardReleaseFlavor($pt) : '';
                    if ($fl !== '' && !($paramByRef[$name] ?? false)) {
                        $out .= $this->rcRetainReg('%arg.' . $name, $fl);
                    } elseif (($paramArrayHinted[$name] ?? false) && isset($bound[$name]) && !($paramByRef[$name] ?? false)) {
                        // an erased `array` the body rebinds is untracked, and its entry store separates it from the
                        // caller's buffer only when the frame counts too
                        $buf = $this->ssa->allocReg();
                        $out .= '  ' . $buf . ' = and i64 %arg.' . $name . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n"
                            . $this->rcRetainReg($buf, 'vec');
                    }
                }
            } elseif (isset($genBoxed[$name])) {
                $gb = $this->ssa->allocReg();
                $out .= '  ' . $gb . ' = call ptr @__mir_ref_new(i64 ' . (string)\Compile\MemoryAbi::CELL_NULL . ")\n";
                $gbi = $this->ssa->allocReg();
                $out .= '  ' . $gbi . ' = ptrtoint ptr ' . $gb . " to i64\n";
                $out .= $this->genStoreAt($fr, $off, $gbi);
                $this->rt->needsRefCells = true;
            } else {
                $out .= $this->genStoreAt($fr, $off, '0');
            }
        }
        foreach ($bound as $bn => $bt) {
            if (isset($genBoxed[$bn])) { continue; }
            $at = $this->ssa->allocReg();
            $out .= '  ' . $at . ' = getelementptr inbounds i8, ptr ' . $fr . ', i64 ' . (string)(self::GEN_HEADER + 8 * $locals[$bn]) . "\n";
            if (isset($this->locals->globalBacked[$bn])) {
                // a `static` / `global` name: unbound, a store through the reference lands in its cell
                $ga = $this->ssa->allocReg();
                $out .= '  ' . $ga . ' = ptrtoint ptr ' . $this->locals->globalBacked[$bn] . " to i64\n";
                $out .= '  store i64 ' . $ga . ', ptr ' . $at . "\n";
                continue;
            }
            $cur = $this->ssa->allocReg();
            $out .= '  ' . $cur . ' = load i64, ptr ' . $at . "\n";
            if (!isset($paramNames[$bn]) && ($bt->kind === Type::KIND_CELL || $bt->kind === Type::KIND_UNKNOWN)) {
                $cur = (string)\Compile\MemoryAbi::CELL_NULL;
            }
            $own = $this->ssa->allocReg();
            $out .= '  ' . $own . ' = getelementptr inbounds i8, ptr ' . $fr . ', i64 ' . (string)(self::GEN_HEADER + 8 * $locals['@unb.' . $bn]) . "\n";
            $out .= '  store i64 ' . $cur . ', ptr ' . $own . "\n";
            $oa = $this->ssa->allocReg();
            $out .= '  ' . $oa . ' = ptrtoint ptr ' . $own . " to i64\n";
            $out .= '  store i64 ' . $oa . ', ptr ' . $at . "\n";
        }
        $ri = $this->ssa->allocReg();
        $out .= '  ' . $ri . ' = ptrtoint ptr ' . $fr . " to i64\n";
        $out .= '  ret i64 ' . $ri . "\n}\n\n";

        // ── resume ──
        $this->locals->slots = [];
        $this->locals->refLocals = [];
        // A by-ref param's frame slot holds the caller's ADDRESS (the creator stored it): the
        // body reads and writes through it, so a lazy assignment reaches the caller.
        $this->locals->refParamTypes = [];
        $this->locals->refParamRetyped = [];
        foreach ($fn->params as $gp) {
            if ($gp->byRef) {
                $this->locals->refLocals[$gp->name] = true;
                $this->locals->refParamTypes[$gp->name] = $gp->type;
                if ($gp->retypedByRef) { $this->locals->refParamRetyped[$gp->name] = true; }
            }
        }
        foreach ($genBoxed as $gbn => $_) {
            $this->locals->refLocals[$gbn] = true;
            $this->locals->refParamTypes[$gbn] = Type::cell();
        }
        foreach ($bound as $bn => $bt) {
            if (isset($genBoxed[$bn]) || isset($this->locals->globalBacked[$bn])) { continue; }
            $this->locals->refLocals[$bn] = true;
            $this->locals->refParamTypes[$bn] = $bt;
        }
        $this->locals->ownedBoxes = [];
        // a generator frame owns no element boxes; the previous function's slots are not its own
        $this->locals->elemRefBoxes = [];
        $this->locals->elemRefTargets = [];
        $this->locals->aliasLocals = [];
        // the frame words behind conditionally rebound locals: released wherever the frame lets go of its locals
        $this->gen->unbound = [];
        foreach ($bound as $bn => $bt) {
            if (!isset($genBoxed[$bn]) && !isset($this->locals->globalBacked[$bn])) { $this->gen->unbound[$bn] = $bt; }
        }
        $this->frame->returnType = $fn->returnType;
        $this->frame->erasedArrayReturn = false;
        $this->frame->erasedCond = null;
        $this->ehBegin($fn, true);
        $this->ehGenBoxesReady();
        $out .= 'define ' . $defLinkage . 'i64 ' . $resume . '(ptr %frame)' . " {\nentry:\n";
        // Local slots = frame GEPs computed in entry (dominate every block).
        $this->gen->frameSlots = [];
        foreach ($locals as $name => $idx) {
            $off = self::GEN_HEADER + 8 * $idx;
            $slot = $this->ssa->allocReg();
            $out .= '  ' . $slot . ' = getelementptr inbounds i8, ptr %frame, i64 '
                  . (string)$off . "\n";
            $this->locals->slots[$name] = $slot;
            $this->gen->frameSlots[$slot] = true;
        }
        $this->gen->statePtr = $this->ssa->allocReg();
        $out .= '  ' . $this->gen->statePtr . " = getelementptr inbounds i8, ptr %frame, i64 8\n";
        $this->gen->currentPtr = $this->ssa->allocReg();
        $out .= '  ' . $this->gen->currentPtr . " = getelementptr inbounds i8, ptr %frame, i64 16\n";
        $this->gen->keyPtr = $this->ssa->allocReg();
        $out .= '  ' . $this->gen->keyPtr . " = getelementptr inbounds i8, ptr %frame, i64 24\n";
        $this->gen->nextKeyPtr = $this->ssa->allocReg();
        $out .= '  ' . $this->gen->nextKeyPtr . " = getelementptr inbounds i8, ptr %frame, i64 32\n";
        $this->gen->sentPtr = $this->ssa->allocReg();
        $out .= '  ' . $this->gen->sentPtr . " = getelementptr inbounds i8, ptr %frame, i64 40\n";
        $this->gen->retvalPtr = $this->ssa->allocReg();
        $out .= '  ' . $this->gen->retvalPtr . " = getelementptr inbounds i8, ptr %frame, i64 48\n";

        $this->gen->entryArenaSp = '';
        if ($this->locals->hasTry) {
            $this->rt->needsArena = true;
            $this->gen->entryArenaSp = $this->ssa->allocReg();
            $out .= '  ' . $this->gen->entryArenaSp . " = load i64, ptr @__mir_arena_sp\n";
        }
        $st = $this->ssa->allocReg();
        $out .= '  ' . $st . ' = load i64, ptr ' . $this->gen->statePtr . "\n";
        $startLabel = $this->ssa->allocLabel('gen.start');

        // The body first: the switch below has one entry per yield EMITTED, and
        // a `finally` holding a yield is emitted once per jump that leaves it
        // (a `return`, a destroy) besides its own place.
        $savedInGen = $this->gen->inGenerator;
        $savedCounter = $this->gen->yieldCounter;
        $this->gen->inGenerator = true;
        $this->gen->yieldCounter = 0;
        $bodyIr = $this->ehLower($this->emitNode($fn->body));
        $nYields = $this->gen->yieldCounter;
        $this->gen->inGenerator = $savedInGen;
        $this->gen->yieldCounter = $savedCounter;

        $cases = '';
        for ($k = 1; $k <= $nYields; $k = $k + 1) {
            $cases .= '    i64 ' . (string)$k . ', label %gen.resume.' . (string)$k . "\n";
        }
        // Destroying a frame that is not finished re-enters it at `-2 - state`
        // ({@see EmitLlvmRuntime}'s `__mir_gen_destroy`): each yield carries the
        // exit of a generator abandoned there, and a frame nobody started gives
        // back the params it owns.
        for ($k = 1; $k <= $nYields; $k = $k + 1) {
            $cases .= '    i64 ' . (string)(-2 - $k) . ', label %gen.destroy.' . (string)$k . "\n";
        }
        $cases .= "    i64 -2, label %gen.destroy.0\n";
        $cases .= "    i64 -1, label %gen.done\n";
        // FINISHED unless it yields again: an exception that leaves the body
        // ends the generator, as in php, and nothing re-enters a frame whose
        // locals the unwind already gave back.
        $out .= '  store i64 -1, ptr ' . $this->gen->statePtr . "\n";
        // A try's saved backtrace depth is only valid for the resume that entered it: a
        // later resume may run at another depth, so a catch must restore THIS resume's.
        if ($this->rt->needsBacktrace) {
            foreach ($locals as $name => $_idx) {
                if (\str_starts_with((string)$name, '@try.bt.')) {
                    $bd = $this->ssa->allocReg();
                    $out .= '  ' . $bd . " = load i64, ptr @__mir_bt_depth\n";
                    $out .= '  store i64 ' . $bd . ', ptr ' . $this->locals->slots[$name] . "\n";
                }
            }
        }
        $out .= '  switch i64 ' . $st . ', label %' . $startLabel . " [\n" . $cases . "  ]\n";
        $out .= "gen.destroy.0:\n" . $this->genOwnDropsIr($fn->ownGenParams) . $this->genUnboundDropsIr() . "  br label %gen.done\n";
        $out .= "gen.done:\n  ret i64 0\n";
        $out .= $startLabel . ":\n" . $bodyIr;

        // Fell off the end → finished.
        $out .= $this->genFinishCurrent();
        $out .= '  store i64 -1, ptr ' . $this->gen->statePtr . "\n";
        $out .= "  ret i64 0\n" . $this->ehEnd() . "}\n\n";
        return $out;
    }

    /** Take the +1 of a param the frame owns ({@see FunctionDef::$ownGenParams}), at the depth its drop gives back. */
    private function genParamOwn(FunctionDef $fn, string $name, string $reg): string
    {
        $op = $fn->ownGenParams[$name] ?? null;
        if ($op === null) { return ''; }
        return $this->rcRetainReg($reg, $this->rcReleaseFlavor($op));
    }

    /**
     * The drops of a frame abandoned with `$ops` Own — the flow's set at that
     * point, read out of the frame slots.
     * @param array<string, \Compile\Mir\MemoryOp_> $ops
     */
    private function genOwnDropsIr(array $ops): string
    {
        $out = '';
        foreach ($ops as $name => $op) {
            if (isset($this->locals->refLocals[$name]) || !isset($this->locals->slots[$name])) { continue; }
            $out .= $this->ownDropIr($this->locals->slots[$name], $op);
        }
        return $out;
    }

    /** Release what each `@unb.` word holds ({@see \Compile\Mir\LocalSlots::boundRefTypes}): the local's value while
     *  it was not bound. The word is cleared, since an unwind out of a finishing frame passes here again. */
    private function genUnboundDropsIr(): string
    {
        $out = '';
        foreach ($this->gen->unbound as $name => $type) {
            $flavor = $this->boxValueFlavor($type);
            if ($flavor === '') { continue; }
            $slot = $this->locals->slots['@unb.' . $name];
            $v = $this->ssa->allocReg();
            $out .= '  ' . $v . ' = load i64, ptr ' . $slot . "\n  store i64 0, ptr " . $slot . "\n";
            $out .= $this->rcReleaseReg($v, $flavor);
        }
        return $out;
    }

    /** Drop the value the frame holds in `current`@16 (a tagged cell, or 0). */
    private function genDropCurrent(): string
    {
        $old = $this->ssa->allocReg();
        return '  ' . $old . ' = load i64, ptr ' . $this->gen->currentPtr . "\n"
             . $this->rcReleaseReg($old, 'cell');
    }

    /** Drop the key the frame holds in `key`@24 (a tagged cell, or 0). */
    private function genDropKey(): string
    {
        $old = $this->ssa->allocReg();
        return '  ' . $old . ' = load i64, ptr ' . $this->gen->keyPtr . "\n"
             . $this->rcReleaseReg($old, 'cell');
    }

    /**
     * Box the value `$v` just emitted into a cell the FRAME owns: a fresh
     * producer's +1 moves in, a borrow is co-owned. `$deep` cellifies an array
     * payload — the cell channel's shape; else the box only tags.
     */
    private function genBoxOwned(Node $v, bool $deep): string
    {
        if ($deep && $v->type->kind !== Type::KIND_UNKNOWN) {
            $out = $this->retainCellPayload($v);
            $out .= $this->boxToCell($v->type, $v);
            return $out . $this->coerceToI64();
        }
        $out = $this->boxToCellShallow($v->type);
        $out .= $this->coerceToI64();
        if (!$this->yieldValueFresh($v)) {
            $out .= $this->rcRetainReg($this->lastValue, 'cell');
        }
        return $out;
    }

    /**
     * A generator that finishes lets go of its last value: `current()` and
     * `key()` are null from here on, as in php, and the frame no longer holds
     * the value the readers each took their own +1 of.
     */
    private function genFinishCurrent(): string
    {
        $this->rt->needsTagged = true;
        $out = $this->genDropCurrent() . $this->genDropKey() . $this->genUnboundDropsIr();
        $bn = $this->ssa->allocReg();
        $out .= '  ' . $bn . " = call i64 @__manticore_box_null()\n";
        $out .= '  store i64 ' . $bn . ', ptr ' . $this->gen->keyPtr . "\n";
        return $out . '  store i64 ' . $bn . ', ptr ' . $this->gen->currentPtr . "\n";
    }

    /**
     * Is a value yielded on the SHALLOW path an owned producer, whose +1 the
     * frame takes over? The same producer set {@see retainCellPayload} names
     * for a cell slot; anything else is a borrow the frame co-owns.
     */
    private function yieldValueFresh(Node $v): bool
    {
        $v = \Compile\Mir\Ownership::promotedInvoke($v);
        $k = $v->type->kind;
        if ($k === Type::KIND_STRING) { return $this->isFreshStringTemp($v); }
        if ($k === Type::KIND_OBJ || $k === Type::KIND_ARRAY) {
            if ($v->kind === Node::KIND_ARRAY_LIT || $v->kind === Node::KIND_CLOSURE) { return true; }
            return $this->freshRcArgFlavor($v) !== '';
        }
        if ($this->condOwnsResult($v)) { return true; }
        $vk = $v->kind;
        return $vk === Node::KIND_CALL || $vk === Node::KIND_METHOD_CALL
            || $vk === Node::KIND_STATIC_CALL || $vk === Node::KIND_INVOKE
            || $vk === Node::KIND_ARRAY_LIT || $vk === Node::KIND_NEW_OBJ || $vk === Node::KIND_NEW_DYN_OBJ
            || $vk === Node::KIND_CLONE || $vk === Node::KIND_CONCAT
            || $vk === Node::KIND_CLOSURE || \Compile\Mir\BitOp::mintsFresh($v);
    }


    /** `store i64 <val>, ptr (base + off)` — a frame header/local write. */
    private function genStoreAt(string $base, int $off, string $val): string
    {
        if ($off === 0) {
            return '  store i64 ' . $val . ', ptr ' . $base . "\n";
        }
        $p = $this->ssa->allocReg();
        return '  ' . $p . ' = getelementptr inbounds i8, ptr ' . $base . ', i64 '
             . (string)$off . "\n  store i64 " . $val . ', ptr ' . $p . "\n";
    }

    /**
     * Collect generator-frame local names (body `StoreLocal` targets, plus
     * foreach value/key vars) into `$locals` (name → slot index), preserving
     * any already present (the params).
     * @param array<string,int> $locals
     */
    private function collectGenLocals(Node $n, array &$locals): void
    {
        // A name bound by reference has no StoreLocal: without a frame slot its alloca dies
        // at the yield, or the foreach that binds it finds no slot at all.
        if ($n->kind === Node::KIND_REF_ADDR || $n->kind === Node::KIND_REF_BIND || $n->kind === Node::KIND_REF_ALIAS) {
            if (!isset($locals[$n->target])) { $locals[$n->target] = \count($locals); }
            if ($n->kind === Node::KIND_REF_ALIAS && !isset($locals[$n->source])) { $locals[$n->source] = \count($locals); }
        }
        if ($n->kind === Node::KIND_STORE_LOCAL) {
            $name = $n->name;
            if (!isset($locals[$name])) { $locals[$name] = \count($locals); }
        } elseif ($n->kind === Node::KIND_TRY_CATCH) {
            $tc = $n;
            // A catch variable (`catch (E $e)`) is bound by emitTryCatch via a
            // direct slot store, not a StoreLocal — collect it so it gets a
            // frame slot (else `$e` has no slot and `$e->m()` reads garbage).
            foreach ($tc->catches as $mc) {
                $cv = $this->catchVar($mc);
                if ($cv !== null && !isset($locals[$cv])) { $locals[$cv] = \count($locals); }
            }
            // Depth snapshots ($idb / $od) — a yield inside the try makes the
            // resume switch bypass the entry-block SSA, so they live in frame
            // slots (reloaded at the depth-restore points).
            $tc->genDepthSlot = \count($locals);
            $locals["@try.d." . (string)$tc->genDepthSlot] = \count($locals);
            // The backtrace snapshot needs a cell for the same reason, and
            // unconditionally like the depth one: it is written where the `try`
            // sits and read in the catch landing pad, so an inline alloca is
            // bypassed by the resume switch exactly the same way.
            $tc->genBtSlot = \count($locals);
            $locals["@try.bt." . (string)$tc->genBtSlot] = \count($locals);
            if ($tc->hasFinally) {
                $tc->genOuterSlot = \count($locals);
                $locals["@try.o." . (string)$tc->genOuterSlot] = \count($locals);
                // Two cells: pending-flag + pending-value (finally rethrow).
                $tc->genPendSlot = \count($locals);
                $locals["@try.pf." . (string)$tc->genPendSlot] = \count($locals);
                $locals["@try.pv." . (string)$tc->genPendSlot] = \count($locals);
            }
        } elseif ($n->kind === Node::KIND_FOREACH) {
            if (!isset($locals[$n->valueVar])) { $locals[$n->valueVar] = \count($locals); }
            if ($n->keyVar !== null && !isset($locals[$n->keyVar])) {
                $locals[$n->keyVar] = \count($locals);
            }
            // Iterator state that crosses a yield in the body must live in the
            // frame (the resume entry-switch re-enters mid-loop, killing SSA /
            // stack allocas). An ARRAY foreach needs two slots (cursor + array
            // ptr); a GENERATOR foreach needs one (the sub-generator ptr).
            if ($this->foreachBodyYields($n->body)) {
                $n->genSlotBase = \count($locals);
                $locals["@fe.0." . (string)$n->genSlotBase] = \count($locals);
                if (!$this->isGeneratorType($n->array->type)) {
                    $locals["@fe.1." . (string)$n->genSlotBase] = \count($locals);
                    // The owners of the walk's snapshot copy and of a fresh iterable: an
                    // alloca would be dead by the resume, and the loop end released its garbage.
                    $locals["@fe.2." . (string)$n->genSlotBase] = \count($locals);
                    $locals["@fe.3." . (string)$n->genSlotBase] = \count($locals);
                }
            }
            // The OBJECT path's synthetic iterator local is created at EMIT
            // time, so inside a generator it had no frame slot and its alloca
            // landed in whatever branch the foreach sat in — which the resume
            // switch jumps straight past, so the loop's own blocks loaded a slot
            // nothing dominated (invalid IR). Name it here, like every other
            // generator local, and the emitter finds it already placed.
            if ($n->iterName === '') {
                $n->iterName = '@it.' . (string)$this->iterCounter;
                $this->iterCounter = $this->iterCounter + 1;
            }
            if (!isset($locals[$n->iterName])) { $locals[$n->iterName] = \count($locals); }
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            $this->collectGenLocals($c, $locals);
        }
    }


    /**
     * `yield`, `yield $v`, `yield $k => $v` inside a resume body: store the
     * key + value into the frame, set `state` to this yield's index, and
     * `ret 1` (suspend). The matching `gen.resume.<k>` label (a switch
     * target) re-enters here; the yield EXPRESSION's value is then the value
     * passed in via `send()` (the frame's `sent` slot, 0/null otherwise).
     * The key is an explicit `$k` or the auto-increment `nextkey` counter.
     */
    private function emitYield(\Compile\Mir\Yield_ $n): string
    {
        if (!$this->gen->inGenerator) {
            throw new \RuntimeException('EmitLlvm: yield outside a generator');
        }
        $y = $n;
        if ($y->from) {
            throw new \RuntimeException('EmitLlvm: `yield from` not yet implemented');
        }
        $out = '';
        $val = '0';
        if ($y->value !== null) {
            $out .= $this->emitNode($y->value);
            // `current`@16 is SELF-DESCRIBING, like `key`@24 beside it: every
            // consumer reads it through an erased or cell-typed channel, so a raw
            // word left the two sides disagreeing and each value decoded as a
            // tag-6 double (symfony's Table rendered borders around blank cells).
            //
            // WHICH box depends on the channel the consumers read, and that is
            // this generator's ELEMENT type — every consumer types itself off it
            // ({@see InferNodes::inferForeach}, {@see InferCalls}).
            //
            //  - a CELL channel (heterogeneous yields, or a bare `Generator` /
            //    `Traversable` hint that carries no element) means the consumer
            //    reads elements as cells, so a yielded array must be cellified:
            //    the plain `boxToCell`. Doing this WITHOUT moving the consumers
            //    is what got the two earlier attempts reverted — they then read
            //    the cellified elements raw and saw empty strings.
            //  - a CONCRETE channel means the consumer unboxes back to that type
            //    and reads elements raw, so the payload must not be touched:
            //    {@see EmitLlvmBuiltins::boxToCellShallow} tags and nothing else,
            //    and the round trip is exactly the word this used to store raw.
            //
            // No retain either way for the shallow one — it creates no ownership,
            // and the consumer reads `current` before the next resume, as always.
            //
            // ⚠ Producer and consumers are ONE unit. Do not touch a side alone.
            $genElem = null;
            $frt = $this->frame->returnType;
            if ($frt !== null && $frt->element !== null) { $genElem = $frt->element; }
            $cellChannel = $genElem === null
                || $genElem->kind === Type::KIND_CELL
                || $genElem->kind === Type::KIND_UNKNOWN;
            // ⚠ An UNKNOWN value takes the runtime classify even on the cell
            // channel: `boxToCell` sends unknown to `box_int`, which tags an
            // array as an integer and every consumer then reads the empty
            // array. This is not rare — a generator closure over a bare-`array`
            // capture types its foreach value unknown, which is symfony's
            // TableRows shape exactly.
            //
            // ★ The frame OWNS what it holds in `current`: every reader takes
            // its own +1 ({@see EmitLlvmControl::emitForeachGeneratorFrom},
            // {@see EmitLlvmObjects::genCurrentRetain}) and the frame drops the
            // previous value here and the last one when it finishes. A borrowed
            // slot left a fresh yield (`yield new M(...)`) with no owner at all
            // — every message of `foreach ($ws as $m)` leaked. The cell channel
            // is a cell-slot store like any other: co-own a borrow, and a
            // rebuilt array's fresh source is dropped by the box itself.
            $out .= $this->genBoxOwned($y->value, $cellChannel);
            $val = $this->lastValue;
        }
        // Key: explicit `$k =>`, else the auto-increment counter (then bump it).
        // The key is stored BOXED: a generator's keys have no single static
        // type (`yield "a" => 1` beside an auto-incrementing int), so a raw
        // carrier left the reader guessing and a string key came back as its
        // pointer. The foreach key var is typed cell to match.
        // ★ The frame OWNS `key` exactly as it owns `current`: it drops the
        // previous one here and the last when it finishes, and every reader
        // takes its own +1.
        if ($y->key !== null) {
            $out .= $this->emitNode($y->key);
            $out .= $this->genBoxOwned($y->key, true);
            $nkv = $this->lastValue;
            $out .= $this->genDropKey();
            $out .= '  store i64 ' . $nkv . ', ptr ' . $this->gen->keyPtr . "\n";
        } else {
            $nk = $this->ssa->allocReg();
            $out .= '  ' . $nk . ' = load i64, ptr ' . $this->gen->nextKeyPtr . "\n";
            $this->rt->needsTagged = true;
            $nkb = $this->ssa->allocReg();
            $out .= '  ' . $nkb . ' = call i64 @__manticore_box_int(i64 ' . $nk . ")\n";
            $out .= $this->genDropKey();
            $out .= '  store i64 ' . $nkb . ', ptr ' . $this->gen->keyPtr . "\n";
            $nk1 = $this->ssa->allocReg();
            $out .= '  ' . $nk1 . ' = add i64 ' . $nk . ", 1\n";
            $out .= '  store i64 ' . $nk1 . ', ptr ' . $this->gen->nextKeyPtr . "\n";
        }
        $out .= $this->genDropCurrent();
        $out .= '  store i64 ' . $val . ', ptr ' . $this->gen->currentPtr . "\n";
        $k = $this->gen->yieldCounter + 1;
        $this->gen->yieldCounter = $k;
        $out .= '  store i64 ' . (string)$k . ', ptr ' . $this->gen->statePtr . "\n";
        $out .= "  ret i64 1\n";
        // Destroyed while suspended here: php runs the `finally` of every try
        // the yield sits in (no catch), then the frame lets go of its locals —
        // the path of an exception nothing catches, so the drops are the ones
        // the flow gives that unwind.
        $out .= 'gen.destroy.' . (string)$k . ":\n";
        $nFin = $this->cf->finallyCount();
        $out .= $this->emitPendingDiscard() . $this->emitFinallysLeaving($nFin);
        $out .= $this->genOwnDropsIr($nFin > 0 ? $this->cf->finallyOwn(0) : $y->ownLive);
        $out .= $this->genUnboundDropsIr();
        $out .= $this->releaseFramedAggIters();
        $out .= "  ret i64 0\n";
        $out .= 'gen.resume.' . (string)$k . ":\n";
        // `$gen->throw($e)` injection: on resume, a pending exception makes the
        // suspended `yield` expression raise — caught by an enclosing try in the
        // generator (the raise is an invoke to its landing pad, in this same
        // resume function), else propagated to the consumer.
        if ($this->gen->throwUsed) {
            $gt = $this->ssa->allocReg();
            $out .= '  ' . $gt . " = load ptr, ptr @__mir_gen_throw\n";
            $inj = $this->ssa->allocReg();
            $out .= '  ' . $inj . ' = icmp ne ptr ' . $gt . ", null\n";
            $thrL = $this->ssa->allocLabel('gen.inject');
            $contL = $this->ssa->allocLabel('gen.resumed');
            $out .= '  br i1 ' . $inj . ', label %' . $thrL . ', label %' . $contL . "\n";
            $out .= $thrL . ":\n";
            $out .= "  store ptr null, ptr @__mir_gen_throw\n";
            $out .= $this->ehMarkRaise($this->emitRethrowAt($gt), $y->ownLive);
            $out .= $contL . ":\n";
        }
        // Resumed: the yield expression evaluates to the sent-in value.
        // It MOVES out of the frame's slot — the expression owns it ({@see
        // \Compile\Mir\Ownership::tempCellOwned}) and the next resume nobody
        // sends into reads null.
        $sent = $this->ssa->allocReg();
        $out .= '  ' . $sent . ' = load i64, ptr ' . $this->gen->sentPtr . "\n";
        $this->rt->needsTagged = true;
        $sn = $this->ssa->allocReg();
        $out .= '  ' . $sn . " = call i64 @__manticore_box_null()\n";
        $out .= '  store i64 ' . $sn . ', ptr ' . $this->gen->sentPtr . "\n";
        $this->lastValue = $sent;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** Indirectly call a generator's resume fn (ptr at frame@0). */
    private function genResumeCall(string $frame): string
    {
        $fnw = $this->ssa->allocReg();
        $out  = '  ' . $fnw . ' = load i64, ptr ' . $frame . "\n";
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = inttoptr i64 ' . $fnw . " to ptr\n";
        $rr = $this->ssa->allocReg();
        $out .= '  ' . $rr . ' = call i64 ' . $fp . '(ptr ' . $frame . ")\n";
        return $out;
    }

    /**
     * `foreach ($arr as [$k =>] $v)` over a vec (int keys) or assoc
     * (string keys). i64 index loop; element/value copied into the
     * value-var slot each iteration (key into the key-var slot). `&$v`
     * writes the slot back into the array element at the step block.
     * `break`/`continue` use the loop labels (continue → step, so a
     * by-ref writeback still runs).
     */
    /** Emit a GEP to generator frame slot `$idx`; sets lastValue to the ptr. */
    private function genFrameSlotPtr(int $idx): string
    {
        $p = $this->ssa->allocReg();
        $this->lastValue = $p;
        $this->lastValueType = 'ptr';
        return '  ' . $p . ' = getelementptr inbounds i8, ptr %frame, i64 '
             . (string)(self::GEN_HEADER + 8 * $idx) . "\n";
    }

    /** Reload the frame-stored array ptr into a fresh SSA; sets lastValue. */
    private function genReloadArr(string $arrSlot): string
    {
        $ai = $this->ssa->allocReg();
        $out = '  ' . $ai . ' = load i64, ptr ' . $arrSlot . "\n";
        $ap = $this->ssa->allocReg();
        $out .= '  ' . $ap . ' = inttoptr i64 ' . $ai . " to ptr\n";
        $this->lastValue = $ap;
        $this->lastValueType = 'ptr';
        return $out;
    }
}
