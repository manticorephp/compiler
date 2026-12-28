<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Node;
use Compile\Mir\Type;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\ClassDef;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\ClassName_;
use Compile\Mir\RefAlias_;
use Compile\Mir\RefBind_;
use Compile\Mir\RefAddr_;
use Compile\Mir\Isset_;
use Compile\Mir\Unset_;
use Compile\Mir\Throw_;
use Compile\Mir\TryCatch_;
use Compile\Mir\SsaBuilder;
use Compile\Mir\LocalSlots;
use Compile\Mir\ControlFlow;
use Compile\Mir\ArenaContext;

/**
 * Object / member-access emitters extracted from {@see EmitLlvm}: new, property
 * & dynamic-property access/store, static props/calls, virtual dispatch, method
 * calls, refs (alias/bind), isset/unset, class-name, and the property-offset /
 * subclass / extends resolution helpers. Pure $this-bound; behaviour unchanged.
 * Split out 2026-06-08.
 */
trait EmitLlvmObjects
{
    // ── Objects ────────────────────────────────────────────────
    //
    // Instance layout:
    //   offset 0  : ptr  class descriptor ({i64 class_id, ptr drop_fn})
    //   offset 8  : i64  refcount
    //   offset 16+: properties (8 bytes each, decl order)
    //
    // class_id and drop are read THROUGH the descriptor so both compose
    // across separately-linked objects. `new Foo(args)` → malloc(size) +
    // write header + zero props + call `Foo____construct(i64 thisptr, args…)`.

    /**
     * Allocate an object and initialise its header and property slots. Shared by
     * `new C(…)` and `new $cls(…)`, which differ only in how the class is chosen.
     * Leaves the object POINTER in {@see $lastValue}.
     */
    /**
     * The declared property defaults of a freshly allocated `$class` object
     * (`C____mc_defaults`, own + inherited + mixed-in), run before any
     * constructor. '' when the class declares none.
     */
    private function emitPropDefaultsCall(string $class, string $objPtr): string
    {
        $defSym = $class . '____mc_defaults';
        if (!isset($this->sigs->paramTypes[$defSym])) { return ''; }
        $oi = $this->ssa->allocReg();
        $out = '  ' . $oi . ' = ptrtoint ptr ' . $objPtr . " to i64\n";
        $dr = $this->ssa->allocReg();
        $out .= '  ' . $dr . ' = call i64 @manticore_' . $this->mangle($defSym) . '(i64 ' . $oi . ")\n";
        return $out;
    }

    /** Allocation + the shutdown registry entry for a class that declares `__destruct`. */
    private function emitObjAllocInit(?\Compile\Mir\ClassDef $cd): string
    {
        $out = $this->emitObjAllocInitRaw($cd);
        if ($cd !== null && !$cd->isStruct && $this->resolveMethodClass($cd->name, '__destruct') !== '') {
            $out .= '  call void @__mir_dtor_reg(ptr ' . $this->lastValue . ")\n";
        }
        return $out;
    }
    private function emitObjAllocInitRaw(?\Compile\Mir\ClassDef $cd): string
    {
        $size = $cd === null ? 16 : $cd->instanceSize();
        $isStruct = $cd !== null && $cd->isStruct;
        // Header slot count before properties: 2 (class_id + rc) for a
        // normal object, 0 for a `#[Struct]` value type.
        $hdr = $isStruct ? 0 : 2;
        $obj = $this->ssa->allocReg();
        $out = '  ' . $obj . ' = call ptr @__mir_alloc_tagged(i64 ' . (string)$size . ")\n";
        // Per-CLASS allocation census. The class is known STATICALLY here, and the
        // matching free reads it back out of the descriptor, so the atexit dump can
        // name the producer: `Doctrine\ORM\…\PathExpression: alloc=812004 free=0`.
        // The category counters cannot — they answer "objects leak", never WHOSE.
        if ($cd !== null && !$isStruct) {
            $ix = $this->classCensusIndex();
            if (isset($ix[$cd->name])) { $out .= $this->profClass((string)$ix[$cd->name]); }
        }
        // Header + every default slot from ONE constant template: a store pair per
        // property at every `new` site was 17.8 KB of IR for `new EmitLlvm()`
        // alone. Only word-wide layouts qualify; a narrow `#[TypeDef]` slot keeps
        // the per-slot stores below.
        $tmpl = $isStruct ? '' : $this->objInitTemplate($cd);
        if ($tmpl !== '' && $cd !== null) {
            $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
            $out .= '  call ptr @memcpy(ptr ' . $obj . ', ptr ' . $tmpl
                  . ', i64 ' . (string)$size . ")\n";
            $out .= '  call void @__mir_obj_handle_alloc(ptr ' . $obj . ")\n";
            $this->lastValue = $obj;
            $this->lastValueType = 'ptr';
            return $out;
        }
        if ($isStruct) {
            // A struct has NO header — property slot 0 sits at +0 and there is
            // no rc at +8. Leaving the allocator's RC_TAG_MAGIC at ptr-8 would
            // advertise a header it does not have, and anything that self-routes
            // on that tag (cell_drop, the raw `instanceof` carrier check) reads a
            // property as a descriptor. Restamp with the struct sentinel.
            $stp = $this->ssa->allocReg();
            $out .= '  ' . $stp . ' = getelementptr inbounds i8, ptr ' . $obj . ", i64 -8\n";
            $out .= '  store i64 ' . (string)\Compile\MemoryAbi::STRUCT_TAG_MAGIC
                  . ', ptr ' . $stp . "\n";
        }
        if (!$isStruct) {
            // header[0] = class descriptor ptr ({class_id, drop_fn}); class_id
            // and drop are read THROUGH it so drops compose across objects.
            $out .= '  store i64 ' . $this->lib->descSlotValue($cd) . ', ptr ' . $obj . "\n";
            // header[1] = refcount = 1
            $rcGep = $this->ssa->allocReg();
            $out .= '  ' . $rcGep . ' = getelementptr inbounds i64, ptr ' . $obj . ", i64 1\n";
            $out .= '  store i64 1, ptr ' . $rcGep . "\n";
        }
        // zero each property slot. A CELL (mixed / nullable-scalar `?int`)
        // property must default to a NaN-boxed NULL, not raw 0 — else a read /
        // var_dump dispatches on tag 0 (an invalid cell) and faults.
        if ($cd !== null) {
            foreach ($cd->propertyNames as $pname) {
                // Byte offset from the class's own layout, and a store of exactly
                // the slot's WIDTH. This used to stride `i64` units — one word per
                // property — which wrote four words into a class whose four narrow
                // slots occupy four BYTES, corrupting the heap past the allocation.
                // The layout has one owner; nothing may re-derive it.
                $pGep = $this->ssa->allocReg();
                $out .= '  ' . $pGep . ' = getelementptr inbounds i8, ptr '
                      . $obj . ', i64 ' . (string)$cd->propertyOffset($pname) . "\n";
                $ptype = $cd->propertyTypes[$pname] ?? null;
                // A self-describing cell prop (scalar-nullable OR a `mixed` prop
                // only ever holding scalars) defaults to a boxed NULL so a read
                // dispatches by tag, not on a raw 0. A cell-array backing slot
                // (`$__s`, ever stored an array) stays raw 0. A narrow slot can
                // never be a cell — a NaN-boxed tag does not fit in a byte — so it
                // simply zeroes.
                $w = $cd->propertyWidth($pname);
                if ($w !== 8) {
                    $out .= '  store i' . (string)($w * 8) . ' 0, ptr ' . $pGep . "\n";
                    continue;
                }
                $initVal = $this->cellPropBoxed($ptype, $cd->name, $pname)
                    ? '-3659174697238528' : '0';
                $out .= '  store i64 ' . $initVal . ', ptr ' . $pGep . "\n";
            }
            // Dynamic-property bag starts null (assoc_set allocates lazily).
            if ($cd->usesBag()) {
                $bGep = $this->ssa->allocReg();
                $out .= '  ' . $bGep . ' = getelementptr inbounds i8, ptr '
                      . $obj . ', i64 ' . (string)$cd->bagOffset() . "\n";
                $out .= '  store i64 0, ptr ' . $bGep . "\n";
            }
            $seed = $this->initMapSeed($cd);
            for ($w = 0; $w < $cd->initMapWords; $w = $w + 1) {
                $mGep = $this->ssa->allocReg();
                $out .= '  ' . $mGep . ' = getelementptr inbounds i8, ptr '
                      . $obj . ', i64 ' . (string)($cd->initMapOffset + 8 * $w) . "\n";
                $out .= '  store i64 ' . (string)($seed[$w] ?? 0) . ', ptr ' . $mGep . "\n";
            }
        }
        if (!$isStruct) { $out .= '  call void @__mir_obj_handle_alloc(ptr ' . $obj . ")\n"; }
        $this->lastValue = $obj;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * The constant image of a fresh instance of `$cd` — descriptor, rc 1 and
     * every property default at its offset, the bag and any alignment gap 0 —
     * or '' when the layout has a narrow slot or too few properties to pay.
     * One `private` global per class, named by the class so the part a split
     * puts it in stays byte-stable across unrelated edits.
     */
    /**
     * The init-map words a fresh instance starts with: an UNTYPED property is
     * initialized from birth (php's implicit null), so its bit is set. A lazy
     * ghost's maker clears the map and ORs this image back once its initializer
     * ran ({@see __mc_lazy_make}). Starting it clear made every untyped read the
     * "must not be accessed before initialization" Error once a program made
     * ghosts — Laravel's `$this->appPath ?: …` at boot.
     * @return array<int, int> word index => bits
     */
    private function initMapSeed(\Compile\Mir\ClassDef $cd): array
    {
        $seed = [];
        $wb = \Compile\MemoryAbi::INIT_MAP_WORD_BITS;
        foreach ($cd->initMapProps as $pn => $_) {
            $pm = $cd->propertyMeta[$pn] ?? null;
            if ($pm === null || $pm->typeHint !== '') { continue; }
            $bit = $cd->initMapBit((string)$pn);
            if ($bit < 0) { continue; }
            $wi = \intdiv($bit, $wb);
            $seed[$wi] = ($seed[$wi] ?? 0) | (1 << ($bit % $wb));
        }
        return $seed;
    }

    private function objInitTemplate(?\Compile\Mir\ClassDef $cd): string
    {
        if ($cd === null || $cd->isStruct || \count($cd->propertyNames) < 2) { return ''; }
        $sym = $this->objTemplates[$cd->name] ?? null;
        if ($sym !== null) { return $sym; }
        if ($this->litTablesFlushed) { return ''; }
        $size = $cd->instanceSize();
        $ok = $size % 8 === 0;
        foreach ($cd->propertyNames as $pname) {
            if ($cd->propertyWidth($pname) !== 8 || $cd->propertyOffset($pname) % 8 !== 0) { $ok = false; }
        }
        if (!$ok) { $this->objTemplates[$cd->name] = ''; return ''; }
        /** @var string[] $words */
        $words = \array_fill(0, \intdiv($size, 8), '0');
        $words[0] = $this->lib->descSlotValue($cd);
        $words[1] = '1';
        foreach ($cd->propertyNames as $pname) {
            $ptype = $cd->propertyTypes[$pname] ?? null;
            if ($this->cellPropBoxed($ptype, $cd->name, $pname)) {
                $words[\intdiv($cd->propertyOffset($pname), 8)] = '-3659174697238528';
            }
        }
        foreach ($this->initMapSeed($cd) as $wi => $bits) {
            $at = \intdiv($cd->initMapOffset, 8) + $wi;
            if ($at < \count($words)) { $words[$at] = (string)$bits; }
        }
        $sym = '@.otmpl.' . $this->mangle($cd->name);
        $parts = [];
        foreach ($words as $w) { $parts[] = 'i64 ' . $w; }
        $this->litTableBodies .= $sym . ' = private unnamed_addr constant [' . (string)\count($words)
            . ' x i64] [' . \implode(', ', $parts) . "], align 8\n";
        $this->objTemplates[$cd->name] = $sym;
        return $sym;
    }

    /**
     * `new $cls(args)` — the class is named by a value, so the choice is made at
     * runtime: compare the name against every class whose constructor takes this
     * many arguments, and construct the one that matches.
     *
     * The arguments are evaluated ONCE, before the comparison chain. An arm may
     * box or coerce its own copy of a register, but the argument EXPRESSIONS must
     * not run once per candidate class — that would repeat their side effects.
     *
     * No match yields a null object, which is PHP's "Class not found" — the read
     * that follows faults rather than silently constructing the wrong thing.
     *
     * The CHAIN is one body per module per argument SHAPE, called. It walks every
     * class in the module, so a single site is ~150 bytes × the class table —
     * `newdyn.*` was 94.2 MB of a 1.46 GB symfony-demo T5 module, spread over a
     * handful of sites that each carried their own copy of all 38 759 arms.
     *
     * ★ The handoff said this needed a ctor thunk per class first. It does not.
     * The only site-specific things in an arm are the argument REGISTERS, their
     * static types, `srcArgc` and whether the result is boxed — and `faPush`,
     * which looked like it needed the argument NODES, degenerates to a single
     * constant store here: it emits an overflow array only when `argc > arity`,
     * and the candidate filter below already skips every class where that holds.
     * So the shape (kinds + declared types + srcArgc + boxing) is the key, and
     * everything else is shared.
     */
    private function emitNewDynObj(\Compile\Mir\NewDynObj $n): string
    {
        $out = $this->emitNode($n->classExpr);
        // A name read off an erased channel (`foreach ($static_list as $class)
        // { new $class(); }` — php-cs-fixer's registerBuiltInFixers) is a
        // string CELL, and strcmp dereferenced its tag bits. The string unbox
        // is the identity on a raw pointer ({@see unboxCellArg}).
        $ck = $n->classExpr->type->kind;
        if ($ck === Type::KIND_CELL || $ck === Type::KIND_UNKNOWN) {
            $out .= $this->coerceToI64();
            $out .= $this->unboxCellToType(Type::string_());
        }
        $out .= $this->coerceToI64();
        $nameI = $this->lastValue;
        $rawName = $this->ssa->allocReg();
        $out .= '  ' . $rawName . ' = inttoptr i64 ' . $nameI . " to ptr\n";
        $this->rt->needsStrcmp = true;
        // php resolves a class name case-insensitively, past a leading `\`, and throws for none. The
        // table and the chains compare the declared spelling, so look that up first: a miss here
        // answered a null object, which the next member access took down with SIGSEGV.
        $this->rt->needsIsaDyn = true;
        $namePtr = $this->ssa->allocReg();
        $out .= '  ' . $namePtr . ' = call ptr @' . $this->mirHelperSym('__mir_class_canon') . '(ptr ' . $rawName . ")\n";
        $none = $this->ssa->allocReg();
        $out .= '  ' . $none . ' = icmp eq ptr ' . $namePtr . ", null\n";
        $noneL = $this->ssa->allocLabel('newdyn.noclass');
        $knownL = $this->ssa->allocLabel('newdyn.known');
        $out .= '  br i1 ' . $none . ', label %' . $noneL . ', label %' . $knownL . "\n";
        $out .= $noneL . ":\n";
        $nameSlot = $this->ssa->allocReg();
        $out .= '  ' . $nameSlot . " = alloca i64\n";
        $out .= '  store i64 ' . $nameI . ', ptr ' . $nameSlot . "\n";
        $this->locals->slots['__mc_newdyn_name'] = $nameSlot;
        $out .= $this->emitNode(new \Compile\Mir\Call('__mir_throw_error', [
            new \Compile\Mir\Concat(new \Compile\Mir\Concat(
                new \Compile\Mir\StringConst('Class "', Type::string_()),
                new \Compile\Mir\LoadLocal('__mc_newdyn_name', Type::string_())),
                new \Compile\Mir\StringConst('" not found', Type::string_())),
        ], Type::cell()));
        unset($this->locals->slots['__mc_newdyn_name']);
        $out .= "  unreachable\n";
        $out .= $knownL . ":\n";

        $viaTable = $this->emitNewDynByTable($n, $namePtr);
        if ($viaTable !== null) { return $out . $viaTable; }
        if (\getenv('MANTICORE_DYNM_TRACE') !== false) {
            $ak = '';
            foreach ($n->args as $ta) { $ak .= ($ak === '' ? '' : ',') . $ta->kind . ':' . $ta->type->toString() . ($ta->kind === Node::KIND_SPREAD ? '(' . $this->asSpreadNode($ta)->operand->kind . ')' : ''); }
            \error_log('NEWDYN chain ' . $this->frame->name . ' table=' . (string)\count($this->newDynTable()[2]) . ' args=' . $ak);
        }

        $argRegs = [];
        $argKinds = [];
        $fixedArgs = [];
        // `new $cls(...$arr)`: the pack's length is a run-time property, so each
        // candidate ctor arm expands it against its OWN params. Emitting the
        // Spread_ node as an ordinary argument produced no value at all, so the
        // ctor was handed the stale lastValue — the CLASS NAME — as its first
        // parameter (`new $cls(...['C'])` constructed with 'R').
        $spreadArr = '';
        $spreadElem = null;
        foreach ($n->args as $a) {
            if ($a->kind === Node::KIND_SPREAD) {
                $out .= $this->emitSpreadOperand($a->operand);
                $spreadArr = $this->lastValue;
                $spreadElem = $a->operand->type->element ?? null;
                continue;
            }
            $out .= $this->emitNode($a);
            $argRegs[] = $this->lastValue;
            $argKinds[] = $this->lastValueType;
            $fixedArgs[] = $a;
        }
        $boxResult = $n->type->kind === Type::KIND_CELL;

        // A SPREAD stays spliced: the pack is filled against each candidate's own
        // parameter list, so the arm depends on the site's array register and its
        // element type, not just on a shape.
        if ($spreadArr !== '') {
            return $out . $this->newDynChainIr(
                $namePtr, $argRegs, $argKinds, $fixedArgs,
                $n->srcArgc, $boxResult, $spreadArr, $spreadElem,
            );
        }

        $key = (string)\count($fixedArgs) . '|' . (string)$n->srcArgc
             . '|' . ($boxResult ? '1' : '0');
        $ai = 0;
        foreach ($fixedArgs as $a) {
            $key .= '|' . $a->type->toString() . '#' . $argKinds[$ai];
            $ai = $ai + 1;
        }
        $sym = $this->mirHelperSym('__mir_newdyn_' . \dechex($this->fnvHash64($key)));
        $this->newDynNeeded[$sym] = new \Compile\Mir\NewDynShape(
            $argKinds, $fixedArgs, $n->srcArgc, $boxResult,
        );
        // All-i64 arguments; the body materialises each one back into the kind
        // its key records.
        $callArgs = 'ptr ' . $namePtr;
        $ai = 0;
        foreach ($argRegs as $r) {
            $this->lastValue = $r;
            $this->lastValueType = $argKinds[$ai];
            $out .= $this->coerceToI64();
            $callArgs .= ', i64 ' . $this->lastValue;
            $ai = $ai + 1;
        }
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = call i64 @' . $sym . '(' . $callArgs . ")\n";
        $this->lastValue = $res;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * The shared chains {@see emitNewDynObj} calls, one per argument shape the
     * module used. `noinline` without `optnone`: a dynamic `new` is not cold.
     *
     * Named through {@see EmitLlvm::mirHelperSym} — the class table it walks is
     * module-local knowledge and a `linkonce_odr` body coalesces BY NAME.
     */
    private function emitNewDynFns(): string
    {
        $out = '';
        foreach ($this->newDynNeeded as $sym => $shape) {
            $this->ssa->reset();
            $params = 'ptr %ndy.n';
            $body = '';
            $regs = [];
            $i = 0;
            foreach ($shape->kinds as $k) {
                $p = '%ndy.a' . (string)$i;
                $params .= ', i64 ' . $p;
                if ($k === 'ptr') {
                    $r = $this->ssa->allocReg();
                    $body .= '  ' . $r . ' = inttoptr i64 ' . $p . " to ptr\n";
                    $regs[] = $r;
                } elseif ($k === 'double') {
                    $r = $this->ssa->allocReg();
                    $body .= '  ' . $r . ' = bitcast i64 ' . $p . " to double\n";
                    $regs[] = $r;
                } else {
                    $regs[] = $p;
                }
                $i = $i + 1;
            }
            $this->rt->needsStrcmp = true;
            $body .= $this->newDynChainIr(
                '%ndy.n', $regs, $shape->kinds, $shape->args,
                $shape->srcArgc, $shape->boxResult, '', null,
            );
            $out .= 'define linkonce_odr i64 @' . $sym . '(' . $params . ") noinline {\nentry:\n"
                  . $body . '  ret i64 ' . $this->lastValue . "\n}\n\n";
        }
        foreach ($this->newDynRestNeeded as $sym => [$srcArgc, $boxResult]) {
            $this->ssa->reset();
            $this->rt->needsStrcmp = true;
            $body = $this->newDynChainIr('%ndy.n', [], [], [], $srcArgc, $boxResult,
                '%ndy.s', Type::cell(), $this->newDynTable()[2]);
            $out .= 'define linkonce_odr i64 @' . $sym . "(ptr %ndy.n, ptr %ndy.s) noinline {\nentry:\n"
                  . $body . '  ret i64 ' . $this->lastValue . "\n}\n\n";
        }
        return $out;
    }

    /**
     * The name→class comparison chain itself, over registers rather than AST.
     * Sets {@see EmitLlvm::$lastValue} to the constructed object word.
     *
     * @param string[] $argRegs
     * @param string[] $argKinds
     * @param Node[]   $fixedArgs
     * @param array<string, bool> $skip classes the caller already served from its table
     */
    private function newDynChainIr(
        string $namePtr,
        array $argRegs,
        array $argKinds,
        array $fixedArgs,
        int $srcArgc,
        bool $boxResult,
        string $spreadArr,
        ?Type $spreadElem,
        array $skip = [],
    ): string {
        $out = '';
        $argc = \count($fixedArgs);
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $endL = $this->ssa->allocLabel('newdyn.end');

        foreach ($this->classes as $cd) {
            // An abstract class is never instantiated: its constructor may have
            // no body at all (symfony/string AbstractString), and php refuses it.
            if ($cd->isStruct || $cd->isAbstract) { continue; }
            if (isset($skip[$cd->name])) { continue; }
            $ctorClass = $this->resolveMethodClass($cd->name, '__construct');
            $ptypes = [];
            $tmask = [];
            $ahmask = [];
            $need = 0;
            if ($ctorClass !== '') {
                $ptypes = $this->sigs->paramTypes[$ctorClass . '____construct'] ?? [];
                $ahmask = $this->sigs->arrayHintedParams[$ctorClass . '____construct'] ?? [];
                $tmask = $this->sigs->taggedParams[$ctorClass . '____construct'] ?? [];
                // Param 0 is the implicit `$this`.
                $need = \count($ptypes) - 1;
                if ($need < 0) { $need = 0; }
            }
            // Accept a defaulted constructor (argc <= total): the trailing
            // optional params are default-filled below. Exact-arity sites are
            // unchanged (no padding). Matches lowerNewDynExpr's relaxed set.
            if ($argc > $need) { continue; }

            $hitL = $this->ssa->allocLabel('newdyn.hit');
            $nextL = $this->ssa->allocLabel('newdyn.next');
            $lit = $this->strLitId($this->pool->intern($cd->name));
            $cmp = $this->ssa->allocReg();
            $out .= '  ' . $cmp . ' = call i32 @strcmp(ptr ' . $namePtr . ', ptr ' . $lit . ")\n";
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
            $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
            $out .= $hitL . ":\n";
            $out .= $this->emitObjAllocInit($cd);
            $objPtr = $this->lastValue;
            $out .= $this->emitPropDefaultsCall($cd->name, $objPtr);
            $objInt = $this->ssa->allocReg();
            $out .= '  ' . $objInt . ' = ptrtoint ptr ' . $objPtr . " to i64\n";
            if ($ctorClass !== '') {
                $argList = 'i64 ' . $objInt;
                $ai = 0;
                foreach ($fixedArgs as $a) {
                    $this->lastValue = $argRegs[$ai];
                    $this->lastValueType = $argKinds[$ai];
                    if (($tmask[$ai + 1] ?? false) && $a->type->kind !== Type::KIND_CELL) {
                        $out .= $this->boxToCell($a->type);
                    } else {
                        $out .= $this->coerceToI64();
                        $out .= $this->unboxCellArg($a, $ptypes, $ai + 1, $ahmask);
                        $this->takeCellStrArgOwn();
                        // No temp list on this path: never let the flag reach another site.
                        $this->takeScalarStrArgTemp();
                    }
                    $argList .= ', i64 ' . $this->lastValue;
                    $ai = $ai + 1;
                }
                $padDrops = '';
                if ($spreadArr !== '') {
                    // The pack covers every param past the fixed prefix; each
                    // defaulted one it does not reach falls back to its default.
                    [$sir, $sregs] = $this->emitSpreadFill(
                        $spreadArr, $argc + 1, $ptypes, $tmask, $spreadElem,
                        $ctorClass . '____construct');
                    $out .= $sir;
                    foreach ($sregs as $rg) { $argList .= ', i64 ' . $rg; }
                } else {
                    // Default-fill the trailing optional ctor params (param 0 is
                    // `$this`, provided args cover [1 .. argc]).
                    $out .= $this->emitDefaultArgPad($ctorClass . '____construct', $argc + 1, true);
                    $argList .= $this->lastPadArgs;
                    $padDrops = $this->lastPadDrops;
                }
                // func_get_args() channel: what the SOURCE wrote, before the pad
                // above widened the list. Kept across the merge with the spread
                // arm — the two are independent, and dropping this makes a ctor
                // reading func_get_arg() see the padded arity instead.
                //
                // `argc <= need` above is what makes this expressible in a SHARED
                // body: with no surplus there is no overflow array to rebuild
                // from the argument nodes, only `store i64 <srcArgc>`.
                $out .= $this->faPush($this->lsbTarget($ctorClass, '__construct', $cd->name),
                    $srcArgc, $fixedArgs, 1);
                $cr = $this->ssa->allocReg();
                $out .= $this->ctorCallIr($cr, $cd->name, $this->lsbTarget($ctorClass, '__construct', $cd->name), $argList);
                $out .= $padDrops;
            } elseif ($spreadArr !== '') {
                // no constructor: a positional surplus is ignored, a string key is php's "Unknown named parameter"
                $out .= $this->arrayCountFromPtrIr($spreadArr);
                $cnt = $this->lastValue;
                [$hs, $hit, $npos] = $this->emitSpreadNameHits($spreadArr, [], $cnt);
                $out .= $hs . $this->emitSpreadUnknownNameCheck($spreadArr, $cnt, $npos, $hit, []);
            }
            // The MIR node is typed CELL (`new_dyn %n() : cell`), so the value
            // has to BE one — this stored the bare `ptrtoint` instead, and every
            // consumer that checks the tag rather than masking it saw a
            // non-object: `get_class(new $cls())` answered '' because its tag!=8
            // arm is the default. Property reads hid it, because cellToPtr's
            // 48-bit mask leaves a raw pointer unchanged.
            //
            // Boxed HERE and not at the join: the miss path below stores 0 for a
            // name no class matched, and a 0 payload under an object tag would
            // send get_class's class_id load to address 0. Left raw, that 0 still
            // fails the tag check and falls to the '' arm, which is the behaviour
            // php's "Class not found" case degrades to here.
            if ($boxResult) {
                $this->rt->needsTagged = true;
                $bx = $this->ssa->allocReg();
                $out .= '  ' . $bx . ' = call i64 @__manticore_box_object(ptr ' . $objPtr . ")\n";
                $out .= '  store i64 ' . $bx . ', ptr ' . $slot . "\n";
            } else {
                $out .= '  store i64 ' . $objInt . ', ptr ' . $slot . "\n";
            }
            $out .= '  br label %' . $endL . "\n";
            $out .= $nextL . ":\n";
        }
        $out .= '  store i64 0, ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = load i64, ptr ' . $slot . "\n";
        $this->lastValue = $res;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `new $cls(args)` through a module table of `{ class name, ctor trampoline }`
     * instead of one strcmp arm per class of the program at every site (1 154 in
     * php-cs-fixer's PDOStatement::makeObject, PDO::makeStatement and
     * ConsoleBundle::addCompilerPassIfExists, plus the shared per-shape chains).
     *
     * Only where the trampolines already exist — they are the same
     * `__mc_rtramp_C____construct` bodies the dynamic-method table and
     * reflection synthesize — so no new call site feeds inference. A class the
     * table does not carry (prelude, abstract, a by-ref / variadic constructor)
     * keeps its arm in the chain behind the lookup, which reads the same packed
     * arguments. Null = not this shape.
     */
    private function emitNewDynByTable(\Compile\Mir\NewDynObj $n, string $namePtr): ?string
    {
        [$rows, $count, $inTable] = $this->newDynTable();
        if ($count === 0) { return null; }
        $pack = null;
        $packElem = null;
        $packCell = false;
        $packErased = false;
        $plain = true;
        foreach ($n->args as $a) {
            if ($a->kind !== Node::KIND_SPREAD) { continue; }
            if (\count($n->args) !== 1) { return null; }
            $op = $this->asSpreadNode($a)->operand;
            $pt = $op->type;
            // An untyped `$parameters` (a cell) or a bare `array` (erased) rides as the pack the
            // trampolines take, as in the dynamic-method table; the operand is read ONCE, before the
            // lookup, so a plain property / element read is as good as a local.
            $packCell = $pt->kind === Type::KIND_CELL;
            $packErased = $pt->kind === Type::KIND_UNKNOWN;
            $plain = $op->kind === Node::KIND_LOAD_LOCAL
                || $op->kind === Node::KIND_PROPERTY_ACCESS || $op->kind === Node::KIND_ARRAY_ACCESS;
            if (!$pt->isVec() && !$packCell && !$packErased) { return null; }
            $el = $pt->element;
            if (!$packCell && !$packErased && $el !== null && $el->kind !== Type::KIND_CELL && $el->kind !== Type::KIND_UNKNOWN) {
                $packElem = $el;
            }
            $pack = $op;
        }
        // A pack that is not a plain read (a call, a cast, a ternary) may be an owned temp: the operand
        // is evaluated once, here, and given back after the construction by whatever flavor says so.
        if ($pack !== null && !$plain && $packElem !== null) { return null; }
        $ownFlavor = '';
        $ownReg = '';
        $out = '';
        $fresh = $pack === null || $packElem !== null;
        if ($pack !== null && $packErased) {
            $out .= $this->emitNode($pack);
            $out .= $this->coerceToI64();
            $ownReg = $this->lastValue;
            $ownFlavor = $plain ? '' : $this->freshRcArgFlavor($pack);
            $out .= $this->cellToPtr();
        } elseif ($pack !== null && $packCell) {
            $out .= $this->emitNode($pack);
            $out .= $this->coerceToI64();
            $packCellReg = $this->lastValue;
            $ownReg = $packCellReg;
            $ownFlavor = $plain ? '' : $this->freshRcArgFlavor($pack);
            $out .= $this->cellTagIr($packCellReg);
            $isArr = $this->ssa->allocReg();
            $out .= '  ' . $isArr . ' = icmp eq i64 ' . $this->cellTagReg . ", 7\n";
            $packGood = $this->ssa->allocLabel('newdyn.array');
            $packBad = $this->ssa->allocLabel('newdyn.nonarray');
            $out .= '  br i1 ' . $isArr . ', label %' . $packGood . ', label %' . $packBad . "\n";
            $out .= $packBad . ":\n";
            $out .= $this->emitNamedFatal('PHP Fatal error: Only arrays and Traversables can be unpacked');
            $out .= "  unreachable\n";
            $out .= $packGood . ":\n";
            $payload = $this->ssa->allocReg();
            $out .= '  ' . $payload . ' = and i64 ' . $packCellReg . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
            $argsPtr = $this->ssa->allocReg();
            $out .= '  ' . $argsPtr . ' = inttoptr i64 ' . $payload . " to ptr\n";
            $this->lastValue = $argsPtr;
        } elseif ($pack !== null) {
            $out .= $this->emitNode($pack);
            $ownFlavor = $plain ? '' : $this->freshRcArgFlavor($pack);
            $out .= $this->coerceToI64();
            $ownReg = $this->lastValue;
            $out .= $this->coerceToPtr();
            if ($packElem !== null) {
                $out .= $this->emitVecToCellArray($packElem);
                $out .= $this->cellToPtr();
            }
        } else {
            $elems = [];
            foreach ($n->args as $a) { $elems[] = new \Compile\Mir\ArrayElement_(null, $a); }
            $out .= $this->emitNode(new \Compile\Mir\ArrayLit($elems, Type::vec(Type::cell())));
            $out .= $this->coerceToPtr();
        }
        $argsP = $this->lastValue;
        $this->dynfExtraBodies .= $this->dynfLookupFn();
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = call ptr @__mc_dynf_lookup(ptr ' . $namePtr . ', ptr ' . $rows
              . ', i64 ' . (string)$count . ")\n";
        $hit = $this->ssa->allocReg();
        $out .= '  ' . $hit . ' = icmp ne ptr ' . $fp . ", null\n";
        $tabL = $this->ssa->allocLabel('newdyn.tab');
        $chainL = $this->ssa->allocLabel('newdyn.rest');
        $endL = $this->ssa->allocLabel('newdyn.done');
        $out .= '  br i1 ' . $hit . ', label %' . $tabL . ', label %' . $chainL . "\n";
        $out .= $tabL . ":\n";
        $ai = $this->ssa->allocReg();
        $out .= '  ' . $ai . ' = ptrtoint ptr ' . $argsP . " to i64\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 ' . $fp . '(i64 0, i64 ' . $ai . ")\n";
        $boxResult = $n->type->kind === Type::KIND_CELL;
        if ($boxResult) {
            $out .= '  store i64 ' . $r . ', ptr ' . $slot . "\n";
        } else {
            $raw = $this->ssa->allocReg();
            $out .= '  ' . $raw . ' = and i64 ' . $r . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
            $out .= '  store i64 ' . $raw . ', ptr ' . $slot . "\n";
        }
        $out .= '  br label %' . $endL . "\n";
        $out .= $chainL . ":\n";
        // The classes the table does not serve (every prelude class: Reflection,
        // Intl, PDO, Ds…) depend on nothing of the site but argc and boxing:
        // one chain per pair, called — spliced, each site carried all its arms.
        $rest = $this->mirHelperSym('__mir_newdyn_rest_' . \str_replace('-', 'm', (string)$n->srcArgc)
            . ($boxResult ? '_b' : '_r'));
        $this->newDynRestNeeded[$rest] = [$n->srcArgc, $boxResult];
        $rr = $this->ssa->allocReg();
        $out .= '  ' . $rr . ' = call i64 @' . $rest . '(ptr ' . $namePtr . ', ptr ' . $argsP . ")\n";
        $out .= '  store i64 ' . $rr . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        if ($fresh) {
            $ri = $this->ssa->allocReg();
            $out .= '  ' . $ri . ' = ptrtoint ptr ' . $argsP . " to i64\n";
            $out .= $this->rcReleaseReg($ri, 'veccell');
        }
        if ($ownFlavor !== '' && $ownReg !== '') { $out .= $this->rcReleaseReg($ownReg, $ownFlavor); }
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = load i64, ptr ' . $slot . "\n";
        $this->lastValue = $res;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * The module's `[n x { ptr name, ptr ctor trampoline }]` for {@see
     * emitNewDynByTable}: every class whose trampoline was synthesized and whose
     * constructor takes plain by-value arguments. Built once per module.
     *
     * @return array{string, int, array<string, bool>} [symbol, rows, class names in it]
     */
    private function newDynTable(): array
    {
        if ($this->newDynTableCache !== null) { return $this->newDynTableCache; }
        /** @var array<string, string> $byLower lower-cased class name => row */
        $byLower = [];
        $in = [];
        foreach ($this->classes as $cd) {
            if ($cd->isStruct || $cd->isAbstract || $cd->isPreludeClass) { continue; }
            $tramp = \Compile\Mir\Passes\TrampolineSynth::symBase($cd->name, '__construct');
            if (!isset($this->sigs->paramTypes[$tramp])) { continue; }
            $ctorCls = $this->resolveMethodClass($cd->name, '__construct');
            if ($ctorCls !== '') {
                $mm = $this->classes[$ctorCls]->methodMeta['__construct'] ?? null;
                if ($mm === null || !\Compile\Mir\Passes\TrampolineSynth::invokable($mm)) { continue; }
            }
            $byLower[\strtolower($cd->name)] = '{ ptr, ptr } { ptr ' . $this->strLitId($this->pool->intern($cd->name))
                    . ', ptr @manticore_' . $this->mangle($tramp) . ' }';
            $in[$cd->name] = true;
        }
        // Sorted for {@see dynfLookupFn}'s binary search: a scan of every class in the program
        // per `new $class` was 11% of a Laravel request, one per fetched row in PDO's FETCH_CLASS.
        \ksort($byLower, SORT_STRING);
        /** @var string[] $rows */
        $rows = [];
        foreach ($byLower as $row) { $rows[] = $row; }
        if ($rows === []) {
            $this->newDynTableCache = ['', 0, []];
            return $this->newDynTableCache;
        }
        $sym = '@.newdyn.rows';
        $this->dynfExtraBodies .= $sym . ' = private unnamed_addr constant [' . (string)\count($rows)
            . ' x { ptr, ptr }] [' . \implode(', ', $rows) . "]\n";
        $this->newDynTableCache = [$sym, \count($rows), $in];
        return $this->newDynTableCache;
    }

    private function emitNewObj(\Compile\Mir\NewObj $n): string
    {
        // ClassDef keys are canonical names without a leading namespace slash.
        // NewObj nodes created through a qualified AST path may still carry the
        // slash, and the old direct lookup silently downgraded such a known
        // class to the 16-byte unknown-object fallback. That is fatal for
        // compiler-internal objects (LocalSlots/SsaBuilder): their constructors
        // then write fields at +16 and beyond the allocation, corrupting a later
        // array pointer and eventually crashing in __mir_array_cow_str.
        $className = \ltrim($n->class, '\\');
        $cd = $this->classes[$className] ?? $this->classes[$n->class] ?? null;
        // No class of that name exists anywhere in the program: php's
        // `Error: Class "X" not found`, raised when reached. This allocated a
        // bare 16-byte header and ran on — `new \WeakMap()` then took array
        // paths over an object and SIGSEGV'd (symfony's ProgressBar).
        if ($cd === null) {
            $what = isset($this->interfaceNames[$className]) ? 'interface ' : (isset($this->enums[$className]) ? 'enum ' : '');
            $thr = new \Compile\Mir\Call(
                '__mir_throw_error',
                [new \Compile\Mir\StringConst($what !== '' ? 'Cannot instantiate ' . $what . $className : 'Class "' . $className . '" not found', Type::string_())],
                Type::cell(),
            );
            $out = $this->emitBuiltin($thr) ?? '';
            $this->lastValue = 'null';
            $this->lastValueType = 'ptr';
            return $out;
        }
        // An ABSTRACT class is never instantiated: php raises
        // `Error: Cannot instantiate abstract class X`. The one way here is a
        // `new static` in the abstract class's own unspecialised copy (every
        // subclass runs its late-bound one), and its constructor may itself be
        // abstract — a call to a body that does not exist, which failed the
        // whole assemble (symfony/string's AbstractString).
        if ($cd->isAbstract && !$n->bare) {
            $thr = new \Compile\Mir\Call(
                '__mir_throw_error',
                [new \Compile\Mir\StringConst('Cannot instantiate abstract class ' . $cd->name, Type::string_())],
                Type::cell(),
            );
            $out = $this->emitBuiltin($thr) ?? '';
            $this->lastValue = 'null';
            $this->lastValueType = 'ptr';
            return $out;
        }
        $out = $this->emitObjAllocInit($cd);
        $obj = $this->lastValue;
        // `__mc_new_uninit('C')` (unserialize, newInstanceWithoutConstructor):
        // the defaults run, no CONSTRUCTOR BODY does — php's own split.
        $out .= $this->emitPropDefaultsCall($n->class, $obj);
        // ctor call — resolve through the parent chain (a subclass
        // with no ctor inherits its parent's).
        $ctorClass = $n->bare ? '' : $this->resolveMethodClass($n->class, '__construct');
        if ($ctorClass !== '') {
            $objInt = $this->ssa->allocReg();
            $out .= '  ' . $objInt . ' = ptrtoint ptr ' . $obj . " to i64\n";
            $argList = 'i64 ' . $objInt;
            $argTemps = [];
            /** @var string[] tagged cell arg temps to drop after the call */
            $cellArgTemps = [];
            $rcArgRegs = [];
            $rcArgFlavs = [];
            $cellBoxSlots = [];
            $cellBoxTmps = [];
            $cellBoxTypes = [];
            $reboxSlots = [];
            $reboxTmps = [];
            $refSlotDrops = '';
            /** @var array<int, array{0: Node, 1: string}> */
            $cellBoxDrops = [];
            // Ctor param 0 is the implicit `$this`, so call arg `ai` maps to
            // param `ai + 1` — unbox a cell arg bound to a scalar param.
            $ptypes = $this->sigs->paramTypes[$ctorClass . '____construct'] ?? [];
            $ahmask = $this->sigs->arrayHintedParams[$ctorClass . '____construct'] ?? [];
            $tmask = $this->sigs->taggedParams[$ctorClass . '____construct'] ?? [];
            // A ctor takes by-ref params like any other method, and this loop
            // did not honour them: `new ConsoleSectionOutput($s, $this->sections,
            // …)` against `array &$sections` handed over the array POINTER, and
            // the callee's array_unshift wrote the relocated buffer back through
            // it — into the empty-array singleton's LENGTH field, which every
            // later `= []` then copied as a length of 0xa77…, so the first
            // append to any such array wrote off the end of the world.
            $mask = $this->sigs->refParams[$ctorClass . '____construct'] ?? [];
            $spreadPack = '';
            $ai = 0;
            $out .= $this->trampBindPrepare($n->args, $mask, 1, $ptypes, true, $ctorClass . '____construct');
            foreach ($n->args as $a) {
                // `new C(...$arr)`: expand the pack across the ctor's remaining
                // params (param 0 is `$this`). Without an arm here the Spread_
                // node emitted no value and the ctor read whatever lastValue
                // still held, so `new R(...['C'])` constructed from garbage.
                if ($a->kind === Node::KIND_SPREAD) {
                    $out .= $this->emitSpreadOperand($a->operand);
                    $spreadPack = $this->lastValue;
                    [$sir, $sregs] = $this->emitSpreadFill(
                        $this->lastValue, $ai + 1, $ptypes, $tmask,
                        $a->operand->type->element ?? null, $ctorClass . '____construct', $a->operand->type);
                    $out .= $sir;
                    foreach ($sregs as $rg) { $argList .= ', i64 ' . $rg; }
                    $ai = \count($ptypes) - 1;
                    continue;
                }
                if ($this->argIsByRef($mask, $ai + 1, $a)
                    && $this->isByRefAddressable($a)
                    && $this->byRefNeedsCellUnbox($a, $ptypes, $ai + 1)) {
                    // A CELL lvalue (a vivified out-variable) bound to a
                    // raw-payload by-ref param: hand over an untagged scratch
                    // slot and re-box what the ctor left. Passing the cell slot
                    // makes the ctor dereference the tag bits.
                    $out .= $this->emitByRefCellUnboxArg($a, $ptypes[$ai + 1] ?? null, $this->byRefArgErrCtx($ctorClass . '____construct', $ai + 1));
                    $reboxSlots[] = $this->refBoxSlot;
                    $reboxTmps[] = $this->refBoxTmp;
                } elseif ($this->argIsByRef($mask, $ai + 1, $a)
                    && $this->isByRefAddressable($a)
                    && $this->byRefNeedsCellBox($a, $ptypes, $ai + 1)) {
                    // The mirror: a concrete lvalue bound to a `mixed &$var`.
                    $out .= $this->emitByRefCellBox($a);
                    $cellBoxSlots[] = $this->refBoxSlot;
                    $cellBoxTmps[] = $this->refBoxTmp;
                    $cellBoxTypes[] = $a->type;
                } elseif ($this->argIsByRef($mask, $ai + 1, $a)) {
                    $out .= $this->emitByRefArg($a);
                } elseif ($mask[$ai + 1] ?? false) {
                    $out .= $this->emitRefValueSlot($a, $ptypes[$ai + 1] ?? null, $n->srcArgc, $ai, $ahmask[$ai + 1] ?? false,
                        $ctorClass . '____construct', $ai + 1);
                    $refSlotDrops .= $this->lastRefSlotDrop;
                } elseif (($tmask[$ai + 1] ?? false) && $a->type->kind !== Type::KIND_CELL) {
                    // Tagged (mixed/union) ctor param: NaN-box the arg by its
                    // static type so the ctor reads the runtime tag. What the box
                    // left behind is the CALLER's, as on every other call path
                    // ({@see emitStaticCall}): `new Token([T_WHITESPACE, $ws])`
                    // — php-cs-fixer's every whitespace edit — leaked the literal.
                    $out .= $this->emitArgCollectingLitElems($a, null, false);
                    $this->cellifyMoveBlocked = true;
                    $out .= $this->boxToCell($a->type, $a);
                    $this->cellifyMoveBlocked = false;
                    $cellBoxDrops[] = [$a, $this->lastValue];
                } else {
                    $litMark = \count($this->litElemDropRegs);
                    $out .= $this->emitArgCollectingLitElems($a, $ptypes[$ai + 1] ?? null);
                    $out .= $this->coerceToI64();
                    // A fresh CELL temp is dropped by its TAGGED word ({@see
                    // EmitLlvmCalls::emitCall}, same arm).
                    $cellTmp = $this->isFreshCellTemp($a);
                    if ($cellTmp) { $cellArgTemps[] = $this->lastValue; }
                    $out .= $this->unboxCellArg($a, $ptypes, $ai + 1, $ahmask);
                    $cso = $this->takeCellStrArgOwn();
                    if ($cso !== '') { $argTemps[] = $cso; }
                    if ($cellTmp) {
                        // ★ Already released by its TAGGED word above; asking
                        // `freshRcArgFlavor` too drops the same temp twice.
                        // Latent here since the ctor arm landed — a fresh cell
                        // argument to a CONSTRUCTOR is simply rarer than one to
                        // a method. Same defect, same fix, one shape.
                    } elseif ($this->takeScalarStrArgTemp() || $this->isFreshStringTemp($a)) {
                        $argTemps[] = $this->lastValue;
                    } else {
                        // A fresh obj / vec / assoc temp handed to a CONSTRUCTOR
                        // was never released: only `emitCall` (free functions)
                        // did this, so `new Parser((new Lexer())->scan($src))`
                        // stranded the array's own reference — and with it one
                        // element ref per token, forever. 168 411 live
                        // `Lexer\Token` from one compiled file came through here.
                        $rf = \Compile\Debug::$rcCtorArgTemp ? $this->freshRcArgFlavor($a) : '';
                        if ($rf !== '') {
                            $rcArgRegs[] = $this->lastValue;
                            $rcArgFlavs[] = $this->coOwnedArgFlavor($rf, $ptypes, $mask, $ai + 1);
                        }
                        $this->takeLitElemDrops($litMark, $rf !== '', $rcArgRegs, $rcArgFlavs, $this->lastValue);
                    }
                    $this->takeLitElemDrops($litMark, false, $rcArgRegs, $rcArgFlavs);
                }
                $argList .= ', i64 ' . $this->lastValue;
                $ai = $ai + 1;
            }
            // Late static binding: `new C()` constructs with `static == C` even
            // when the ctor body is inherited — route to the C specialisation.
            $ctorTarget = $this->lsbTarget($ctorClass, '__construct', $n->class);
            // Push a frame for the ctor call so __construct's entry btNameFix
            // stamps its OWN (soon-popped) slot, not the caller's top frame.
            // Popped before the throwable capture below, so — like PHP — the
            // constructor never appears in the trace.
            $out .= $this->btPush('__construct', $n->line);
            $out .= $this->faPush($ctorTarget, $n->srcArgc, $n->args, 1, $spreadPack);
            // The call's own temps are listed for an unwind, which skips the releases below.
            [$tmpIr, $tmpHeld] = $this->ehTmpPushAll($rcArgRegs, $rcArgFlavs);
            $out .= $tmpIr;
            $cr = $this->ssa->allocReg();
            $ctorIr = $this->ctorCallIr($cr, $cd->name, $ctorTarget, $argList);
            $out .= $tmpHeld > 0 ? $this->ehTmpMarkCalls($ctorIr) : $ctorIr;
            $out .= $this->btPop();
            $out .= $refSlotDrops;
            $out .= $this->emitByRefCellRebox($reboxSlots, $reboxTmps);
            $ci = 0;
            foreach ($cellBoxTmps as $ctmp) {
                $out .= $this->emitByRefCellWriteBack($ctmp, $cellBoxSlots[$ci], $cellBoxTypes[$ci]);
                $ci = $ci + 1;
            }
            // Free fresh string-temp ctor args (the ctor retained any it
            // stored into a property), matching emitCall.
            $out .= $this->freeStrArgTemps($argTemps);
            foreach ($cellBoxDrops as $cbd) {
                $out .= $this->cellBoxTempDrop($cbd[0]->type, $cbd[1], $cbd[0]);
            }
            foreach ($cellArgTemps as $ct) { $out .= $this->rcReleaseReg($ct, 'cell'); }
            $ri = 0;
            foreach ($rcArgRegs as $rg) {
                $out .= $this->rcReleaseReg($rg, $rcArgFlavs[$ri]);
                $ri = $ri + 1;
            }
            $out .= $this->ehTmpPop($tmpHeld);
        }
        // Capture the `new` site into a Throwable (PHP records it at construction):
        // line and file always — two stores, and `(string)$e` reads them through a
        // cast no demand scan can see — the call stack only when the program
        // queries a trace, since that costs a frame push at every call.
        if ($cd !== null && $this->classImplements($n->class, 'Throwable')) {
            $out .= $this->emitThrowableCapture($obj, $n, $this->rt->needsBacktrace);
        }
        $this->lastValue = $obj;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `$cr = <constructor of $class>($argList)` for a `new`. A constructor that
     * may throw goes through `@__mc_ctorg.*`: its cleanup pad gives the
     * half-built object back the way php's `zend_object_store_ctor_failed`
     * does (no destructor, then the release, so its handle is reused) and
     * resumes. Nothing else owns that object yet: without the pad it leaked,
     * and its destructor ran at shutdown. `alwaysinline`, so the resume
     * becomes the caller's own unwind edge.
     */
    private function ctorCallIr(string $cr, string $class, string $target, string $argList): string
    {
        $callee = '@manticore_' . $this->mangle($target);
        if ($this->nothrow !== null && $this->nothrow->nothrow($target)) {
            return '  ' . $cr . ' = call i64 ' . $callee . '(' . $argList . ")\n";
        }
        $arity = \substr_count($argList, 'i64 ');
        $sym = '@__mc_ctorg.' . $this->mangle($class) . '.' . (string)$arity;
        $key = 'ctorg:' . $sym;
        if (!isset($this->dynamicMethodHelpers[$key])) {
            $this->rt->needsExceptions = true;
            $params = [];
            for ($i = 0; $i < $arity; $i = $i + 1) { $params[] = 'i64 %a' . (string)$i; }
            $pl = \implode(', ', $params);
            $oldSsa = $this->ssa;
            $this->ssa = new \Compile\Mir\SsaBuilder();
            $body = 'define linkonce_odr i64 ' . $sym . '(' . $pl . ') alwaysinline'
                . " {\nentry:\n"
                . '  %r = invoke i64 ' . $callee . '(' . $pl . ") to label %ok unwind label %lp\n"
                . "ok:\n  ret i64 %r\nlp:\n  %l = landingpad { ptr, i32 } cleanup\n";
            if ($this->resolveMethodClass($class, '__destruct') !== '') {
                $body .= "  %p = inttoptr i64 %a0 to ptr\n"
                    . "  call i1 @__mir_dtor_unreg(ptr %p)\n"
                    . "  %hp = getelementptr i8, ptr %p, i64 8\n"
                    . "  %h0 = load i64, ptr %hp\n"
                    . '  %h1 = or i64 %h0, ' . (string)\Compile\MemoryAbi::DTOR_CALLED_MASK . "\n"
                    . "  store i64 %h1, ptr %hp\n";
            }
            $body .= $this->rcReleaseReg('%a0', 'obj') . $this->ehResume('%l') . "}\n\n";
            $this->ssa = $oldSsa;
            $this->dynamicMethodHelpers[$key] = $body;
        }
        return '  ' . $cr . ' = call i64 ' . $sym . '(' . $argList . ")\n";
    }

    /**
     * Store the current call stack (@__mir_bt_name / @__mir_bt_line, innermost
     * first) into a freshly-constructed Throwable's traceNames / traceLines, and
     * the `new` site's line/file into line/file. `$no` is the NewObj.
     */
    private function emitThrowableCapture(string $obj, \Compile\Mir\NewObj $no, bool $withTrace): string
    {
        $cd = $this->classes[$no->class];
        $lineOff = $cd->propertyOffset('line');
        $fileOff = $cd->propertyOffset('file');
        $nmOff = $cd->propertyOffset('traceNames');
        $lnOff = $cd->propertyOffset('traceLines');
        $out = '';
        // line = the `new` site line; file = the source path.
        // Inside a shared helper handed its call site, the site is where it was thrown.
        $site = $this->btLineOverride !== '' && $this->ssa === $this->btLineOverrideSsa;
        $lp = $this->ssa->allocReg();
        $out .= '  ' . $lp . ' = getelementptr inbounds i8, ptr ' . $obj . ', i64 ' . (string)$lineOff . "\n";
        $out .= '  store i64 ' . ($site && $no->line === 0 ? $this->btLineOverride : (string)$no->line) . ', ptr ' . $lp . "\n";
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = getelementptr inbounds i8, ptr ' . $obj . ', i64 ' . (string)$fileOff . "\n";
        $fstr = $this->ssa->allocReg();
        // A shared helper with no site has no file either (built-in code, as php shows it):
        // the file of whichever frame asked for it first named the wrong file elsewhere.
        $fileLit = $site ? $this->btFileOverride
            : $this->strLitId($this->pool->intern($this->cellSinkFnOverride !== null ? "\0" : $this->frameFile()));
        $out .= '  ' . $fstr . ' = ptrtoint ptr ' . $fileLit . " to i64\n";
        $out .= '  store i64 ' . $fstr . ', ptr ' . $fp . "\n";
        if (!$withTrace) { return $out; }
        // Two packed vecs of the active frames, innermost first.
        $out .= $this->emitBtVec('@__mir_bt_name');
        $namesVec = $this->lastValue;
        $np = $this->ssa->allocReg();
        $out .= '  ' . $np . ' = getelementptr inbounds i8, ptr ' . $obj . ', i64 ' . (string)$nmOff . "\n";
        $out .= '  store i64 ' . $namesVec . ', ptr ' . $np . "\n";
        $out .= $this->emitBtVec('@__mir_bt_line');
        $linesVec = $this->lastValue;
        $lnp = $this->ssa->allocReg();
        $out .= '  ' . $lnp . ' = getelementptr inbounds i8, ptr ' . $obj . ', i64 ' . (string)$lnOff . "\n";
        $out .= '  store i64 ' . $linesVec . ', ptr ' . $lnp . "\n";
        $fOff = $cd->propertyOffset('traceFiles');
        if ($fOff >= 0) {
            $out .= $this->emitBtVec('@__mir_bt_file', true);
            $fv = $this->lastValue;
            $fpp = $this->ssa->allocReg();
            $out .= '  ' . $fpp . ' = getelementptr inbounds i8, ptr ' . $obj . ', i64 ' . (string)$fOff . "\n";
            $out .= '  store i64 ' . $fv . ', ptr ' . $fpp . "\n";
        }
        return $out;
    }

    /**
     * The concrete classes a value of interface/unknown type `$iface` can be at
     * runtime — the candidates a `clone` has to dispatch over. Structs and
     * enums are excluded (they carry no rc header and clone as values).
     *
     * @return string[]
     */
    private function cloneImplementers(string $iface): array
    {
        if ($iface === '') { return []; }
        $out = [];
        foreach ($this->classes as $name => $cd) {
            if ($cd->isStruct) { continue; }
            if ($this->isEnumClass($name) || $this->isClosureClass($name)) { continue; }
            if ($name === $iface) { continue; }
            if (!$this->classImplements($name, $iface)) { continue; }
            $out[] = $name;
        }
        return $out;
    }

    /**
     * `clone` over an interface-typed receiver: compare the instance's
     * descriptor word (slot 0) against each candidate's and run that class's
     * own clone. The default arm keeps the historical pass-through, so an
     * implementer this module cannot see behaves exactly as it did — unless
     * `$fallback` names the receiver's own concrete static class, which is
     * then what an instance matching no listed subclass is.
     *
     * @param string[] $impls
     */
    private function emitCloneDispatch(\Compile\Mir\Clone_ $n, string $src, array $impls, string $fallback = ''): string
    {
        $slot = $this->ssa->allocReg();
        $out  = '  ' . $slot . " = alloca i64\n";
        $sp = $this->ssa->allocReg();
        $out .= '  ' . $sp . ' = ptrtoint ptr ' . $src . " to i64\n";
        $out .= '  store i64 ' . $sp . ', ptr ' . $slot . "\n";
        $desc = $this->ssa->allocReg();
        $out .= '  ' . $desc . ' = load i64, ptr ' . $src . "\n";
        $endL = $this->ssa->allocLabel('clonedyn.end');
        foreach ($impls as $name) {
            $cdN = $this->classes[$name];
            $hit = $this->ssa->allocLabel('clonedyn.hit');
            $next = $this->ssa->allocLabel('clonedyn.next');
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i64 ' . $desc . ', '
                  . $this->lib->descSlotValue($cdN) . "\n";
            $out .= '  br i1 ' . $eq . ', label %' . $hit . ', label %' . $next . "\n";
            $out .= $hit . ":\n";
            $out .= $this->emitCloneOfClass($n, $cdN, $name, $src);
            $ci = $this->ssa->allocReg();
            $out .= '  ' . $ci . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
            $out .= '  store i64 ' . $ci . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $next . ":\n";
        }
        if ($fallback !== '') {
            $out .= $this->emitCloneOfClass($n, $this->classes[$fallback], $fallback, $src);
            $fi = $this->ssa->allocReg();
            $out .= '  ' . $fi . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
            $out .= '  store i64 ' . $fi . ', ptr ' . $slot . "\n";
        } else {
            // The pass-through arm hands the SOURCE back. A `clone` is a +1
            // value to every consumer, so this arm takes one too — else the
            // consumer's release freed an object its owner still held.
            $this->rt->needsRc = true;
            $out .= '  call void @__mir_rc_retain(ptr ' . $src . ")\n";
        }
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = load i64, ptr ' . $slot . "\n";
        $rp = $this->ssa->allocReg();
        $out .= '  ' . $rp . ' = inttoptr i64 ' . $res . " to ptr\n";
        $this->lastValue = $rp;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `clone $obj` — allocate a fresh instance of the same class, shallow-copy
     * every property slot (co-owning rc-managed values: both objects share an
     * object/string/array handle), then call `__clone()` if defined. PHP 8.5
     * clone-with overrides land on the copy after `__clone`.
     */
    private function emitClone(\Compile\Mir\Clone_ $n): string
    {
        $rk = $n->object->type->kind;
        // A union names no one layout either: the runtime class decides.
        if ($rk === Type::KIND_CELL || $rk === Type::KIND_UNKNOWN || $rk === Type::KIND_UNION) {
            return $this->emitCloneErased($n);
        }
        $cls = $n->object->type->class ?? '';
        $cd = ($cls !== '' && isset($this->classes[$cls])) ? $this->classes[$cls] : null;
        $out = $this->emitNode($n->object);
        $out .= $this->coerceToPtr();
        $src = $this->lastValue;
        if ($cd === null || $cd->isStruct) {
            // An INTERFACE-typed receiver has no ClassDef, and passing the
            // pointer through made `clone` the IDENTITY — the "copy" was the
            // original, so a write through it hit the shared object. symfony's
            // SymfonyStyle does `new TrimmedBufferOutput(…, false, clone
            // $output->getFormatter())` and then `setDecorated(false)` on that
            // "clone", which switched the REAL console formatter off: the whole
            // app rendered without colour. Dispatch on the runtime class id and
            // clone each implementer concretely; an unknown one still passes
            // through, exactly as before.
            $impls = $cd === null ? $this->cloneImplementers($cls) : [];
            if ($impls !== []) { return $out . $this->emitCloneDispatch($n, $src, $impls); }
            $this->lastValue = $src; $this->lastValueType = 'ptr';
            return $out;
        }
        // A class-typed receiver is any SUBCLASS at run time. Cloning by the
        // static class copied the base's slots under the base's descriptor: the
        // copy lost its class, so `static::class` named the base and a virtual
        // call on it ran whichever override the base's table held. Dispatch
        // over the known subclasses; the static class is the default arm.
        $subs = $this->cloneSubclasses($cls);
        if ($subs !== []) {
            return $out . $this->emitCloneDispatch($n, $src, $subs, $cd->isAbstract ? '' : $cls);
        }
        return $out . $this->emitCloneOfClass($n, $cd, $cls, $src);
    }

    /**
     * The proper subclasses of `$cls` this module knows — what a `clone` of a
     * `$cls`-typed receiver has to tell apart at run time.
     *
     * @return string[]
     */
    private function cloneSubclasses(string $cls): array
    {
        $out = [];
        foreach ($this->classes as $name => $cd) {
            if ($name === $cls || $cd->isStruct) { continue; }
            if ($this->isEnumClass($name) || $this->isClosureClass($name)) { continue; }
            if (!$this->classIsA($name, $cls)) { continue; }
            $out[] = $name;
        }
        return $out;
    }

    /**
     * `clone $v` over a value whose class is not static — a `mixed` element, an
     * untyped foreach value. It passed the word through: the "copy" WAS the
     * original (a write through it hit the shared object), and a NaN-boxed
     * receiver reached the typed consumer as a bare pointer — php-cs-fixer's
     * `$tokensToInsert[] = clone $param` was invalid IR. Strip the tag, clone by
     * the runtime class like an interface receiver, and box the copy back when
     * the node is a cell.
     */
    private function emitCloneErased(\Compile\Mir\Clone_ $n): string
    {
        $out = $this->emitNode($n->object);
        $out .= $this->coerceToI64();
        $unb = $this->ssa->allocReg();
        $out .= '  ' . $unb . ' = and i64 ' . $this->lastValue . ", 281474976710655\n";
        $src = $this->ssa->allocReg();
        $out .= '  ' . $src . ' = inttoptr i64 ' . $unb . " to ptr\n";
        $impls = [];
        foreach ($this->classes as $name => $cd) {
            if ($cd->isStruct) { continue; }
            if ($this->isEnumClass($name) || $this->isClosureClass($name)) { continue; }
            $impls[] = $name;
        }
        if ($impls !== [] && $n->withProps === []) {
            // ONE shared body per module: the chain is every class, and a copy
            // of it at each site multiplied the module by the class count.
            if ($this->cloneErasedSym === '') {
                $sym = $this->mirHelperSym('__mir_clone_erased');
                $helpers = '';
                // Its own counters: numbered from the first requester's frame, the bytes
                // depended on which function asked first.
                $oldSsa = $this->ssa;
                $oldCid = $this->classIdReg;
                $this->ssa = new SsaBuilder();
                $this->ssa->reset();
                $body = $this->emitCloneSwitch($n, '%a0', $impls, $helpers);
                $ret = $this->lastValue;
                $this->ssa = $oldSsa;
                $this->classIdReg = $oldCid;
                if ($body !== '' && $this->irIsClosed($body . '  ret ptr ' . $ret . "\n")) {
                    $this->cloneErasedSym = $sym;
                    $this->vdExtraBodies .= $helpers . 'define linkonce_odr ptr @' . $sym
                        . "(ptr %a0) noinline {\nentry:\n" . $body . '  ret ptr ' . $ret . "\n}\n\n";
                }
            }
            if ($this->cloneErasedSym !== '') {
                $r = $this->ssa->allocReg();
                $out .= '  ' . $r . ' = call ptr @' . $this->cloneErasedSym . '(ptr ' . $src . ")\n";
                $this->lastValue = $r;
                $this->lastValueType = 'ptr';
            } else {
                $out .= $this->emitCloneDispatch($n, $src, $impls);
            }
        } elseif ($impls !== []) {
            $out .= $this->emitCloneDispatch($n, $src, $impls);
        } else {
            $this->lastValue = $src;
            $this->lastValueType = 'ptr';
        }
        if ($n->type->kind !== Type::KIND_CELL) { return $out; }
        $this->rt->needsTagged = true;
        $out .= $this->coerceToPtr();
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @__manticore_box_object(ptr ' . $this->lastValue . ")\n";
        $ret = $this->finishI64($out, $r);
        $this->markCellBoxed($this->lastValue);
        return $ret;
    }

    /**
     * The shared erased-`clone` body: a `switch` on the class id calling one small
     * function per class. The chain of {@see emitCloneDispatch} compared the
     * descriptor against every class in turn and carried each class's slot copy
     * inline — 178K IR lines of one function in a Laravel build.
     *
     * @param string[] $impls
     */
    private function emitCloneSwitch(\Compile\Mir\Clone_ $n, string $src, array $impls, string &$helpers): string
    {
        $out = $this->emitLoadClassId($src);
        $cid = $this->classIdReg;
        $end = $this->ssa->allocLabel('clonesw.end');
        $def = $this->ssa->allocLabel('clonesw.default');
        $switch = '  switch i64 ' . $cid . ', label %' . $def . " [\n";
        $arms = '';
        $phi = [];
        foreach ($impls as $name) {
            $cd = $this->classes[$name];
            $lbl = $this->ssa->allocLabel('clonesw.case');
            $switch .= '    i64 ' . (string)$cd->classId . ', label %' . $lbl . "\n";
            $sym = '@' . $this->mirHelperSym('__mir_clone_c' . (string)$cd->classId);
            $fn = $this->emitCloneClassFn($n, $sym, $cd, $name);
            if ($fn === '') { return ''; }
            $helpers .= $fn;
            $r = $this->ssa->allocReg();
            $arms .= $lbl . ":\n  " . $r . ' = call ptr ' . $sym . '(ptr ' . $src . ")\n  br label %" . $end . "\n";
            $phi[] = '[ ' . $r . ', %' . $lbl . ' ]';
        }
        // The pass-through arm hands the SOURCE back with its own +1 ({@see emitCloneDispatch}).
        $this->rt->needsRc = true;
        $arms .= $def . ":\n  call void @__mir_rc_retain(ptr " . $src . ")\n  br label %" . $end . "\n";
        $phi[] = '[ ' . $src . ', %' . $def . ' ]';
        $res = $this->ssa->allocReg();
        $out .= $switch . "  ]\n" . $arms . $end . ":\n  " . $res . ' = phi ptr ' . \implode(', ', $phi) . "\n";
        $this->lastValue = $res;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** `(ptr src) -> ptr`: the clone of one known class, its own function. */
    private function emitCloneClassFn(\Compile\Mir\Clone_ $n, string $sym, $cd, string $name): string
    {
        $oldSsa = $this->ssa;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $this->ssa = new \Compile\Mir\SsaBuilder();
        $this->ssa->reset();
        $body = $this->emitCloneOfClass($n, $cd, $name, '%src');
        $body .= $this->coerceToPtr();
        $body .= '  ret ptr ' . $this->lastValue . "\n";
        $out = $this->irIsClosed($body) ? 'define internal ptr ' . $sym . "(ptr %src) {\nentry:\n" . $body . "}\n\n" : '';
        $this->ssa = $oldSsa;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        return $out;
    }

    /**
     * The clone body for a KNOWN class: fresh instance, shallow-copied slots
     * (arrays copied by value, other rc handles co-owned), `__clone()`, then the
     * PHP 8.5 clone-with overrides. Shared by the static path and the
     * interface dispatch ({@see emitCloneDispatch}).
     */
    private function emitCloneOfClass(\Compile\Mir\Clone_ $n, $cd, string $cls, string $src): string
    {
        $out = '';
        $size = $cd->instanceSize();
        $new = $this->ssa->allocReg();
        $out .= '  ' . $new . ' = call ptr @__mir_alloc_tagged(i64 ' . (string)$size . ")\n";
        $out .= '  store i64 ' . $this->lib->descSlotValue($cd) . ', ptr ' . $new . "\n";
        $rcGep = $this->ssa->allocReg();
        $out .= '  ' . $rcGep . ' = getelementptr inbounds i64, ptr ' . $new . ", i64 1\n";
        $out .= '  store i64 1, ptr ' . $rcGep . "\n";
        $out .= '  call void @__mir_obj_handle_alloc(ptr ' . $new . ")\n";
        if ($this->resolveMethodClass($cd->name, '__destruct') !== '') {
            $out .= '  call void @__mir_dtor_reg(ptr ' . $new . ")\n";
        }
        // Copy each property slot; co-own rc-managed values (shallow copy).
        foreach ($cd->propertyNames as $pname) {
            $off = $cd->propertyOffset($pname);
            $sg = $this->ssa->allocReg();
            $out .= '  ' . $sg . ' = getelementptr inbounds i8, ptr ' . $src . ', i64 ' . (string)$off . "\n";
            $v = $this->ssa->allocReg();
            $out .= '  ' . $v . ' = load i64, ptr ' . $sg . "\n";
            $dg = $this->ssa->allocReg();
            $out .= '  ' . $dg . ' = getelementptr inbounds i8, ptr ' . $new . ', i64 ' . (string)$off . "\n";
            // The native buffer is the object's own: the copy gets a deep copy
            // (each element co-owned), before any `__clone()` runs.
            if ($this->isBufSlot($cd, $pname)) {
                $this->rt->needsBuf = true;
                $bc = $this->ssa->allocReg();
                $out .= '  ' . $bc . ' = call i64 @__mir_nbuf_clone(i64 ' . $v . ")\n";
                $out .= '  store i64 ' . $bc . ', ptr ' . $dg . "\n";
                continue;
            }
            $pt = $cd->propertyTypes[$pname] ?? null;
            // PHP arrays are VALUES: `clone` must copy each array property (a
            // fresh rc=1 owned buffer, no extra retain), not co-own the handle —
            // else a mutation on the clone (`$b->items[] = x`) aliases the
            // original. Fires for a typed array AND a bare `array` hint whose
            // element erased to unknown (still an array at runtime). A cell
            // (heterogeneous) element takes the tag-aware copy so a boxed inner
            // array separates too; a null slot passes through (copy is NULL-safe).
            // ⛔ NOT for a slot the ref-cell promotion retyped to a CELL. The
            // `array` hint is the SOURCE-level one and survives the promotion,
            // so a `private array $data` bound by `[&$this->data]` still looked
            // array-shaped here and the copy inttoptr'd a NaN-boxed word —
            // SIGSEGV on `clone`, with nibble 7 (ARRAY) still in the address.
            //
            // Copying the cell is also what php DOES: a property holding a
            // reference is SHARED with the clone, not duplicated. Measured on
            // the witness shape — the clone's `__clone` increments
            // `$this->clonesCount` and the ORIGINAL sees it. Deep-copying the
            // array would have broken that even if the pointer had been valid.
            $promoted = $pt !== null && $pt->kind === Type::KIND_CELL;
            $arrHint = !$promoted
                && (($cd->propertyArrayHinted[$pname] ?? false)
                    || ($pt !== null && $pt->isArray()));
            if ($arrHint) {
                $vp = $this->ssa->allocReg();
                $out .= '  ' . $vp . ' = inttoptr i64 ' . $v . " to ptr\n";
                $isCellElem = $pt !== null && $pt->element !== null
                    && $pt->element->kind === Type::KIND_CELL;
                $cp = $this->ssa->allocReg();
                $fn = $isCellElem ? '__mir_array_copy_cells' : '__mir_array_copy';
                $out .= '  ' . $cp . ' = call ptr @' . $fn . '(ptr ' . $vp . ")\n";
                $cpi = $this->ssa->allocReg();
                $out .= '  ' . $cpi . ' = ptrtoint ptr ' . $cp . " to i64\n";
                $out .= '  store i64 ' . $cpi . ', ptr ' . $dg . "\n";
            } else {
                $out .= '  store i64 ' . $v . ', ptr ' . $dg . "\n";
                $out .= $this->rcRetainRawByType($v, $pt);
                // The two slots the class drop gives back that the raw retain
                // above does not take: a cell slot's payload by tag — a REF
                // cell's box included, so the clone SHARES the reference as php
                // does — and a closure slot's env.
                if ($pt !== null && $pt->kind === Type::KIND_CELL) {
                    $out .= '  call void @__mir_cell_retain(i64 ' . $v . ")\n";
                } elseif ($pt !== null && $this->isClosureValueType($pt)) {
                    $this->rt->needsClosureRc = true;
                    $cp = $this->ssa->allocReg();
                    $out .= '  ' . $cp . ' = inttoptr i64 ' . $v . " to ptr\n";
                    $out .= '  call void @__mir_closure_retain(ptr ' . $cp . ")\n";
                }
            }
        }
        // Dynamic-property bag: shallow-share the same assoc pointer.
        if ($cd->usesBag()) {
            $bo = $cd->bagOffset();
            $sg = $this->ssa->allocReg();
            $out .= '  ' . $sg . ' = getelementptr inbounds i8, ptr ' . $src . ', i64 ' . (string)$bo . "\n";
            $bv = $this->ssa->allocReg();
            $out .= '  ' . $bv . ' = load i64, ptr ' . $sg . "\n";
            $dg = $this->ssa->allocReg();
            $out .= '  ' . $dg . ' = getelementptr inbounds i8, ptr ' . $new . ', i64 ' . (string)$bo . "\n";
            $out .= '  store i64 ' . $bv . ', ptr ' . $dg . "\n";
            // Two objects now name ONE bag, so the alias takes a reference: the
            // class drop releases the bag ({@see EmitLlvmRuntime::
            // dropRuntimeBody}) and without this the second drop would free a
            // buffer the first already returned.
            $bp = $this->ssa->allocReg();
            $out .= '  ' . $bp . ' = inttoptr i64 ' . $bv . " to ptr\n";
            $out .= '  call void @__mir_array_retain(ptr ' . $bp . ")\n";
        }
        // The init bitmap travels with the slots it describes.
        for ($w = 0; $w < $cd->initMapWords; $w = $w + 1) {
            $mo = (string)($cd->initMapOffset + 8 * $w);
            $ms = $this->ssa->allocReg();
            $out .= '  ' . $ms . ' = getelementptr inbounds i8, ptr ' . $src . ', i64 ' . $mo . "\n";
            $mv = $this->ssa->allocReg();
            $out .= '  ' . $mv . ' = load i64, ptr ' . $ms . "\n";
            $md = $this->ssa->allocReg();
            $out .= '  ' . $md . ' = getelementptr inbounds i8, ptr ' . $new . ', i64 ' . $mo . "\n";
            $out .= '  store i64 ' . $mv . ', ptr ' . $md . "\n";
        }
        // __clone() hook on the fresh copy.
        $cloneCls = $this->resolveMethodClass($cls, '__clone');
        if ($cloneCls !== '') {
            $ni = $this->ssa->allocReg();
            $out .= '  ' . $ni . ' = ptrtoint ptr ' . $new . " to i64\n";
            $cr = $this->ssa->allocReg();
            $out .= '  ' . $cr . ' = call i64 @manticore_' . $this->mangle($cloneCls)
                  . '____clone(i64 ' . $ni . ")\n";
        }
        // PHP 8.5 clone-with overrides applied last.
        foreach ($n->withProps as $pair) {
            $off = $cd->propertyOffset($pair->name);
            if ($off < 0) { continue; }
            $pt = $cd->propertyTypes[$pair->name] ?? null;
            $out .= $this->emitNode($pair->value);
            if ($pt !== null && $pt->kind === Type::KIND_CELL
                && $pair->value->type->kind !== Type::KIND_CELL) {
                $out .= $this->boxToCell($pair->value->type, $pair->value);
            } else {
                $out .= $this->coerceToI64();
            }
            $pv = $this->lastValue;
            $out .= $this->rcRetainByType($pair->value, $pv, $pt, 4);
            $dg = $this->ssa->allocReg();
            $out .= '  ' . $dg . ' = getelementptr inbounds i8, ptr ' . $new . ', i64 ' . (string)$off . "\n";
            $out .= '  store i64 ' . $pv . ', ptr ' . $dg . "\n";
            $out .= $this->emitInitMark($new, $cd, $pair->name, $off);
        }
        $this->lastValue = $new; $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `\Ffi\Ptr` is its address at run time (no class is linked into a user
     * program), so its whole surface is inline: `->address`, `->isNull()`,
     * `->offset(n)`. A null Ptr is the word 0 (a C NULL), and this is why
     * `isNull()` must not go through the null-receiver guard.
     */
    private function isPtrReceiver(Node $o): bool
    {
        return $o->type->kind === Type::KIND_OBJ && $o->type->class === 'Ffi\\Ptr' && !isset($this->classes['Ffi\\Ptr']);
    }

    private function emitPtrMember(\Compile\Mir\MethodCall_ $n): ?string
    {
        if ($n->method === 'offset' && \count($n->args) === 1) {
            return $this->emitNode(new \Compile\Mir\Call('ptr_offset', [$n->object, $n->args[0]], $n->object->type));
        }
        if ($n->method !== 'isNull' || $n->args !== []) { return null; }
        $out = $this->emitNode(new \Compile\Mir\Call('ptr_to_int', [$n->object], Type::int_()));
        $out .= $this->coerceToI64();
        $c = $this->ssa->allocReg();
        $out .= '  ' . $c . ' = icmp eq i64 ' . $this->lastValue . ", 0\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = zext i1 ' . $c . " to i64\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    private function emitPropertyAccess(PropertyAccess_ $n): string
    {
        $acls = $n->object->type->kind === Type::KIND_OBJ ? ($n->object->type->class ?? '') : '';
        $aerr = $acls !== '' ? $this->propAccessError($acls, $n->property) : '';
        if ($aerr === '') { return $this->emitPropertyAccessAllowed($n); }
        $getCls = $this->resolveMethodClass($acls, '__get');
        if ($getCls !== '') {
            $out = $this->emitNode($n->object);
            $out .= $this->coerceToPtr();
            return $out . $this->emitMagicGetCell($getCls, $this->lastValue, $n->property, $n->type);
        }
        return $this->emitAccessDenied($n->object, $aerr) . $this->emitPropertyAccessAllowed($n);
    }

    private function emitPropertyAccessAllowed(PropertyAccess_ $n): string
    {
        $pa = $n;
        if ($pa->property === 'address' && $this->isPtrReceiver($pa->object)) {
            return $this->emitNode(new \Compile\Mir\Call('ptr_to_int', [$pa->object], Type::int_()));
        }
        // `$byte->value` on a `#[TypeDef]`: the value IS the property. No load, no
        // offset — emit the receiver and stop.
        $td = $pa->object->type->typeDefClass();
        if ($td !== null && isset($this->typeDefs[$td])
            && $pa->property === $this->typeDefs[$td]->typeDefProp) {
            return $this->emitNode($pa->object);
        }
        // Enum case `->name` / `->value` → index the per-enum global
        // table by the case ordinal.
        $ecls = $pa->object->type->class ?? '';
        if ($ecls !== '' && isset($this->enums[$ecls])) {
            return $this->emitEnumProp($pa, $ecls);
        }
        // `$cell->prop` — a tagged object cell (array_first over an obj array,
        // a `mixed` field, a json_decode stdClass): resolve the holder's slot.
        if ($pa->object->type->kind === Type::KIND_CELL) {
            $cr = $this->erasedRecvJoin($this->emitCellPropertyRead($pa));
            return $this->unboxNarrowedObjRead($pa, $cr);
        }
        if ($pa->object->type->kind === Type::KIND_UNION) {
            return $this->emitUnionPropertyAccess($pa);
        }
        // PHP 8.4 property hook: a get hook replaces the read, UNLESS we are
        // emitting this property's own hook (then read the backing slot direct,
        // no infinite re-entry).
        if ($ecls !== '' && isset($this->classes[$ecls])
            && isset($this->classes[$ecls]->propHooks[$pa->property])) {
            $hk = $this->classes[$ecls]->propHooks[$pa->property];
            if ($hk['get'] !== '' && !$this->insideOwnHook($hk)) {
                return $this->emitHookGet($pa->object, $hk['get'], $n->type);
            }
        }
        // Dynamic property on a bag-bearing class (stdClass / dynamic):
        // an undeclared name reads from the property-bag assoc.
        $bcls = $pa->object->type->class ?? '';
        if ($bcls !== '' && isset($this->classes[$bcls])
            && $this->classes[$bcls]->usesBag()
            && $this->classes[$bcls]->propertyOffset($pa->property) === -1) {
            $bcd = $this->classes[$bcls];
            $out = $this->emitNode($pa->object);
            $out .= $this->coerceToPtr();
            $objPtr = $this->lastValue;
            $bg = $this->ssa->allocReg();
            $out .= '  ' . $bg . ' = getelementptr inbounds i8, ptr ' . $objPtr
                  . ', i64 ' . (string)$bcd->bagOffset() . "\n";
            $bagI = $this->ssa->allocReg();
            $out .= '  ' . $bagI . ' = load i64, ptr ' . $bg . "\n";
            $bagP = $this->ssa->allocReg();
            $out .= '  ' . $bagP . ' = inttoptr i64 ' . $bagI . " to ptr\n";
            $kid = $this->pool->intern($pa->property);
            $reg = $this->ssa->allocReg();
                        $out .= '  ' . $reg . ' = call i64 @__mir_bag_get_str(ptr ' . $bagP
                  . ', ptr ' . $this->strLitId($kid) . ")\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
            return $out;
        }
        // Property overloading: an undeclared property on a class that defines
        // __get routes through `$obj->__get('name')`.
        $gcls = $pa->object->type->class ?? '';
        if ($gcls !== '' && isset($this->classes[$gcls])
            && $this->classes[$gcls]->propertyOffset($pa->property) === -1) {
            $getCls = $this->resolveMethodClass($gcls, '__get');
            if ($getCls !== '') {
                $out = $this->emitNode($pa->object);
                $out .= $this->coerceToPtr();
                // Boxed for a CELL consumer only — this access carries its own
                // type, and a concrete one wants the getter's raw value.
                return $out . $this->emitMagicGetCell($getCls, $this->lastValue, $pa->property, $pa->type);
            }
        }
        if (($pa->object->type->class ?? '') === '' && \getenv('MANTICORE_UNKNOWN_PROP_TRACE')) {
            \error_log("UNKPROP\tfn=" . $this->frame->name
                . "\t->" . $pa->property . "\trkind=" . $pa->object->type->kind
                . "\tL" . ($pa->object->line ?: $n->line));
        }
        // A KIND_UNKNOWN receiver (inference lost the class) can't use a static
        // property offset — blind-reading slot 16 mis-slots / SIGSEGVs whenever
        // the real holder lays $prop elsewhere. Recover the class at runtime from
        // the object's class_id and read $prop's REAL per-holder offset.
        if ($pa->object->type->kind === Type::KIND_UNKNOWN) {
            $rr = $this->erasedRecvJoin($this->emitRawPropByClassId($pa));
            return $this->unboxNarrowedObjRead($pa, $rr);
        }
        // The class is KNOWN but does not put `$prop` anywhere — neither on
        // itself nor on any subclass. A static offset here is not a fact, it is
        // the slot-16 default, and 16 is the first field of whatever object
        // actually arrives. That is a silent WRONG READ, which is strictly
        // worse than the runtime dispatch that already exists for the erased
        // receiver, so take that instead.
        //
        // A closure is the shape that makes this reachable in correct code:
        // `Closure::bind($fn, $obj, $scope)` rebinds `$this` to a class the
        // body was not written in, and lowering types `$this` from the LEXICAL
        // class ({@see LowerFns::finishClosure}). symfony's MicroKernelTrait
        // does exactly that — `fn &() => $this->instanceof` sits in the app
        // Kernel and is bound to a PhpFileLoader.
        if (!$this->propHasTypedSlot($pa->object, $pa->property) ) {
            $rr = $this->erasedRecvJoin($this->emitRawPropByClassId($pa));
            return $this->unboxNarrowedObjRead($pa, $rr);
        }
        $out = $this->emitNode($pa->object);
        $out .= $this->coerceToPtr();
        $objPtr = $this->lastValue;
        // php: reading a property of null is a warning; here it throws (a wild load otherwise).
        if (!($pa->object->kind === Node::KIND_LOAD_LOCAL && $pa->object->name === 'this')
            && $pa->object->kind !== Node::KIND_NEW_OBJ) {
            $isNull = $this->ssa->allocReg();
            $out .= '  ' . $isNull . ' = icmp eq ptr ' . $objPtr . ", null\n";
            $out .= $this->emitThrowIf($isNull, 'Error', 'Attempt to read property "' . $pa->property . '" on null');
        }
        if ($pa->initCheck && $this->classLacksProp($pa->object, $pa->property)) {
            $out .= $this->emitHolderGuard($objPtr, $pa->property);
        }
        $out .= $this->propSlotGep($pa->object, $objPtr, $pa->property);
        $gep = $this->lastValue;
        if ($pa->initCheck) {
            $out .= $this->emitInitReadCheck($objPtr, $this->slotHolder($pa->object, $pa->property), $pa->property,
                $this->propertyOffsetOrNull($pa->object, $pa->property) ?? -1, $gep);
        }
        $out .= $this->emitSlotLoad(
            $gep,
            $this->slotHolder($pa->object, $pa->property),
            $pa->property,
            $n->type,
        );
        $loaded = $this->lastValue;
        // The base was a fresh temp (`mk($i)->v`, `(new N($i))->v`) and the read
        // is done with it. {@see EmitLlvm::baseTempRelease}.
        $out .= $this->baseTempRelease($pa->object, $objPtr, true, $n->type);
        if ($n->type->kind === Type::KIND_FLOAT) {
            $regF = $this->ssa->allocReg();
            $out .= '  ' . $regF . ' = bitcast i64 ' . $loaded . " to double\n";
            $this->lastValue = $regF;
            $this->lastValueType = 'double';
        } elseif ($n->type->kind === Type::KIND_OBJ) {
            // An obj-typed property read whose slot may hold a boxed cell (a
            // `mixed` prop holding an object, or one narrowed via a property-path
            // instanceof) — strip the tag so the result is a clean obj ptr. The
            // 48-bit mask is identity on a real heap ptr (no-op for a raw obj).
            $masked = $this->ssa->allocReg();
            $out .= '  ' . $masked . ' = and i64 ' . $loaded . ", 281474976710655\n";
            $this->lastValue = $masked;
        }
        // A slot a `&` promoted holds `cell(REF, box)`; the property IS the
        // referenced value, as an element holding one is ({@see
        // EmitLlvmArrays}'s element read, the same deref).
        if ($n->type->kind === Type::KIND_CELL && $this->propMayHoldRef($pa->object, null, $pa->property)) {
            $this->rt->needsTagged = true;
            $d = $this->ssa->allocReg();
            $out .= '  ' . $d . ' = call i64 @__manticore_deref(i64 ' . $this->lastValue . ")\n";
            $this->propagateCellProvenance($this->lastValue, $d);
            $this->lastValue = $d;
            $this->lastValueType = 'i64';
        }
        if ($n->type->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
            if ($this->cellAssert) {
                $holder = $this->slotHolder($pa->object, $pa->property);
                $declT = $holder !== null ? ($holder->propertyTypes[$pa->property] ?? null) : null;
                $out .= $this->emitCellAssert(
                    $this->lastValue,
                    $n->type->kind,
                    ($holder !== null ? $holder->name : ($pa->object->type->class ?? '?')) . '::$' . $pa->property,
                    $declT !== null ? $declT->toString() : '?',
                );
            }
        }
        return $out;
    }

    /**
     * `$cell->prop` on a tagged object cell whose static class is erased (a
     * `mixed` value, an array_first over an obj array, a json_decode stdClass).
     * The runtime class is recovered from the object's class_id:
     *
     *  - No class declares `$prop` as a fixed slot → a dynamic-property bag
     *    object (stdClass); read the bag by name (the historical json path).
     *  - Exactly one fixed holder and NO bag class exists → the cell can only be
     *    that class; load its slot directly (static fast path, no class_id read).
     *  - Otherwise → a class_id switch: each fixed holder reads its OWN slot
     *    (boxed by that slot's declared type); the default falls back to the bag
     *    read (stdClass dynamic prop) or a null cell.
     *
     * Every arm yields a tagged cell so the erased-type consumer (echo /
     * var_dump / arithmetic) dispatches on the runtime tag.
     */
    /** Fixed property holders are module metadata, so compute them once per
     * property name instead of rescanning every class at every erased read. */
    /**
     * @return \Compile\Mir\ClassDef[]
     */
    private function fixedPropertyHolders(string $prop): array
    {
        if (isset($this->fixedPropertyHoldersCache[$prop])) {
            return $this->fixedPropertyHoldersCache[$prop];
        }
        $fixed = [];
        foreach ($this->classes as $cd) {
            if ($cd->propertyOffset($prop) >= 0) { $fixed[] = $cd; }
        }
        $this->fixedPropertyHoldersCache[$prop] = $fixed;
        return $fixed;
    }

    /**
     * Names of classes with dynamic-property bags, cached once per module.
     * @return string[]
     */
    private function bagClassNames(): array
    {
        if (isset($this->bagClassNamesCache['*'])) {
            return $this->bagClassNamesCache['*'];
        }
        $names = [];
        foreach ($this->classes as $cd) {
            if ($cd->usesBag()) { $names[] = $cd->name; }
        }
        $this->bagClassNamesCache['*'] = $names;
        return $names;
    }

    /**
     * Emit one reusable class-id property reader for `$prop`, covering EVERY arm
     * kind: fixed slots, enum `name`/`value`, `__get` holders, and the dynamic
     * bag (or a boxed null) as the default. Returns a boxed cell, exactly as the
     * inline path does for an erased receiver.
     *
     * It used to be restricted to the fixed-slot-only shape, and that restriction
     * was the whole problem. `$hasBag` is a MODULE-WIDE fact — one class with a
     * dynamic bag anywhere in the program, which every Symfony/Doctrine tree has
     * — so the extraction was dead and each site inlined a full class_id switch.
     * With 3 130 classes that is how one Doctrine function reached 101 MB of IR.
     * Every arm is a function of the SLOT and the NAME, never of the call site,
     * so there is exactly one correct body per property in the module.
     *
     * @param \Compile\Mir\ClassDef[] $fixed
     * @param array<string,\Compile\Mir\EnumDef> $enumArms
     * @param array<string,string> $magic class name → declaring class (a bare `array` would erase its key channel)
     */
    private function cellPropertyReadHelper(string $prop, array $fixed, array $enumArms, array $magic, bool $hasBag, bool $fresh = false, bool $check = false): string
    {
        $key = '__mc_prop_read_' . $this->mangle($prop) . ($fresh ? '__fresh' : '') . ($check ? '__chk' : '');
        // linkonce_odr under the module token, not internal: the module's property tables name
        // every reader, and a split part copies an internal body with each body naming it, so
        // the part holding the tables took all of them (51 MB on symfony-demo).
        $sym = '@' . $this->mirHelperSym('manticore_' . $key);
        if (isset($this->propertyReadHelpers[$key])) { return $sym; }

        $oldSsa = $this->ssa;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $oldCellProv = $this->cellProv;
        $oldCellSinkOrd = $this->cellSinkOrd;
        $oldCellSinkFn = $this->cellSinkFnOverride;
        $this->ssa = new SsaBuilder();
        $this->ssa->reset();
        $this->resetCellGuardFrame();
        $this->cellSinkFnOverride = \ltrim($sym, '@');
        $obj = '%obj';
        $res = $this->ssa->allocReg();
        $out = 'define linkonce_odr i64 ' . $sym . "(ptr %obj) {\nentry:\n";
        $out .= $this->emitLoadClassId($obj);
        $cid = $this->classIdReg;
        $out .= '  ' . $res . " = alloca i64\n";
        $end = $this->ssa->allocLabel('pr.end');
        $def = $this->ssa->allocLabel('pr.default');
        $switch = '  switch i64 ' . $cid . ', label %' . $def . " [\n";
        $bodies = '';
        $hooks = $this->hookPropHolders($prop, 'get');
        $fixed = self::withoutHooked($fixed, $hooks);
        foreach ($hooks as $hc => $hsym) {
            unset($magic[$hc]);
            $lbl = $this->ssa->allocLabel('pr.hook');
            $switch .= '    i64 ' . (string)$this->classes[$hc]->classId . ', label %' . $lbl . "\n";
            $bodies .= $lbl . ":\n" . $this->emitHookGetCell($obj, $hsym);
            $bodies .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $bodies .= '  br label %' . $end . "\n";
        }
        foreach ($fixed as $cd) {
            $lbl = $this->ssa->allocLabel('pr.case');
            $switch .= '    i64 ' . (string)$cd->classId . ', label %' . $lbl . "\n";
            $bodies .= $lbl . ":\n";
            // An erased receiver may hold a lazy ghost. A plain read ($check) also throws on a still-unset
            // typed slot; the unchecked flavor serves isset / `??`, which test it rather than fail on it.
            if ($check && $cd->initChecked($prop)) {
                $bodies .= $this->emitInitReadCheck($obj, $cd, $prop, $cd->propertyOffset($prop), '');
            } elseif ($this->lazyHolder($cd) && $cd->initChecked($prop)) {
                $lzOut = '';
                $lzC = $this->emitInitTest($obj, $cd, $prop, $cd->propertyOffset($prop), '', $lzOut);
                if ($lzC !== '') {
                    $lzL = $this->ssa->allocLabel('pr.lazy');
                    $lzE = $this->ssa->allocLabel('pr.lazyend');
                    $lzW = $this->ssa->allocReg();
                    $bodies .= $lzOut . '  br i1 ' . $lzC . ', label %' . $lzE . ', label %' . $lzL . "\n" . $lzL . ":\n";
                    $bodies .= '  ' . $lzW . ' = ptrtoint ptr ' . $obj . " to i64\n";
                    $bodies .= '  call i64 @manticore___mc_lazy_init(i64 ' . $lzW . ")\n";
                    $bodies .= '  br label %' . $lzE . "\n" . $lzE . ":\n";
                }
            }
            $bodies .= $this->emitFixedPropLoad($obj, $cd, $prop);
            $fv = $this->lastValue;
            // (a typed-array slot boxed a cellified copy: already the +1)
            if ($fresh && $this->fixedPropLoadBorrows($cd, $prop)) { $bodies .= $this->rcRetainReg($fv, 'cell'); }
            $bodies .= '  store i64 ' . $fv . ', ptr ' . $res . "\n";
            $bodies .= '  br label %' . $end . "\n";
        }
        foreach ($enumArms as $ename => $ed) {
            $lbl = $this->ssa->allocLabel('pr.enum');
            $switch .= '    i64 ' . (string)$ed->classId . ', label %' . $lbl . "\n";
            $bodies .= $lbl . ":\n";
            $bodies .= $this->emitEnumCellPropLoad($obj, $ename, $ed, $prop);
            $fv = $this->lastValue;
            if ($fresh) { $bodies .= $this->rcRetainReg($fv, 'cell'); }
            $bodies .= '  store i64 ' . $fv . ', ptr ' . $res . "\n";
            $bodies .= '  br label %' . $end . "\n";
        }
        $magicLbl = '';
        if (\count($magic) >= self::MAGIC_SHARED_MIN) {
            // Not one case per overloading class (~250 on symfony-demo, in each of
            // ~4 400 readers): the default arm asks the module's one predicate.
            $magicLbl = $this->ssa->allocLabel('pr.magic');
            $bodies .= $magicLbl . ":\n" . $this->magicDispatchCall('__get', $obj, $prop, '0');
            $bodies .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $bodies .= '  br label %' . $end . "\n";
            $magic = [];
        }
        foreach ($magic as $cname => $declCls) {
            $lbl = $this->ssa->allocLabel('pr.magic');
            $switch .= '    i64 ' . (string)$this->classes[$cname]->classId . ', label %' . $lbl . "\n";
            $bodies .= $lbl . ":\n";
            $bodies .= $this->emitMagicGetCell($declCls, $obj, $prop);
            $bodies .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $bodies .= '  br label %' . $end . "\n";
        }
        $switch .= "  ]\n";
        $out .= $switch . $bodies . $def . ":\n";
        if ($magicLbl !== '') { $out .= $this->magicHolderBranch('__get', $cid, $magicLbl); }
        if ($hasBag) {
            $out .= $this->emitBagReadByName($prop, $obj, $check);
            $fv = $this->lastValue;
            if ($fresh) { $out .= $this->rcRetainReg($fv, 'cell'); }
            $out .= '  store i64 ' . $fv . ', ptr ' . $res . "\n";
        } else {
            $this->rt->needsTagged = true;
            if ($check) { $out .= $this->emitUndefinedProp($obj, $prop); }
            $null = $this->ssa->allocReg();
            $out .= '  ' . $null . " = call i64 @__manticore_box_null()\n";
            $out .= '  store i64 ' . $null . ', ptr ' . $res . "\n";
        }
        $out .= '  br label %' . $end . "\n";
        $out .= $end . ":\n";
        $ret = $this->ssa->allocReg();
        $out .= '  ' . $ret . ' = load i64, ptr ' . $res . "\n";
        $out .= '  ret i64 ' . $ret . "\n}\n\n";
        $this->propertyReadHelpers[$key] = $out;

        $this->ssa = $oldSsa;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;
        return $sym;
    }

    private function emitCellPropertyRead(PropertyAccess_ $pa): string
    {
        $prop = $pa->property;
        $fixed = $this->fixedPropertyHolders($prop);
        $hasBag = $this->bagClassNames() !== [];
        /** @var string[] $outChunks */
        $outChunks = [$this->emitNode($pa->object)];
        $outChunks[] = $this->erasedRecvGuard($pa);
        $outChunks[] = $this->cellToPtr();
        $objPtr = $this->lastValue;
        // An ENUM case reaching here through an erased carrier — `$e->name` where
        // `$e` is `mixed` (a `unserialize()` result, a mixed param, a generator
        // yield). The singleton is not a normal object: it has no `name` slot,
        // its ordinal sits at +16, and the value comes from a global table (the
        // typed path, emitEnumProp, already knows this). Without arms here the
        // read fell through to a bag read on a non-bag object and faulted.
        $enumArms = [];
        if ($prop === 'name' || $prop === 'value') {
            foreach ($this->enums as $ename => $ed) {
                if ($prop === 'value' && $this->edBacking($ed) === '') { continue; }
                $enumArms[$ename] = $ed;
            }
        }
        // Property overloading on an ERASED receiver: a class that declares
        // __get but not $prop answers through the method, exactly as the typed
        // path already does.
        $magic = $this->magicPropHolders($prop, '__get');
        // A get hook answers for its class as on the typed path; its arms live in the shared reader only.
        $hooked = $this->hookPropHolders($prop, 'get') !== [];
        // Pure dynamic-bag receiver — no concrete holder of $prop.
        if (\count($fixed) === 0 && $enumArms === [] && $magic === [] && !$hooked) {
            return \implode('', $outChunks) . $this->emitBagReadByClassId($pa, $objPtr);
        }
        // Runtime dispatch on the object's class_id. Fixed-slot-only reads are
        // extracted once per property: the caller keeps only the object coercion
        // and a normal call, while the helper owns the shared switch.
        // (a fresh read too: its arms agree on a +1 only in the helper)
        $freshRead = $this->own->hookFreshRead($pa);
        if (\count($fixed) + \count($enumArms) + \count($magic) > 1 || $hooked || $freshRead) {
            $helper = $this->cellPropertyReadHelper($prop, $fixed, $enumArms, $magic, $hasBag, $freshRead, $pa->initCheck);
            $r = $this->ssa->allocReg();
            $outChunks[] = '  ' . $r . ' = call i64 ' . $helper . '(ptr ' . $objPtr . ")\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            // The helper's contract: a boxed cell from every arm.
            $this->markCellOpaque($r);
            return \implode('', $outChunks);
        }
        // Runtime dispatch on the object's class_id.
        $outChunks[] = $this->emitLoadClassId($objPtr);
        $cid = $this->classIdReg;
        $res = $this->ssa->allocReg();
        $outChunks[] = '  ' . $res . " = alloca i64\n";
        $end = $this->ssa->allocLabel('cp.end');
        $def = $this->ssa->allocLabel('cp.default');
        /** @var string[] $switchChunks */
        $switchChunks = ['  switch i64 ' . $cid . ', label %' . $def . " [\n"];
        /** @var string[] $bodyChunks */
        $bodyChunks = [];
        // Classes sharing a slot share an arm {@see canonArm}.
        /** @var array<string, string> */
        $armSeen = [];
        foreach ($fixed as $cd) {
            $lbl = $this->ssa->allocLabel('cp.case');
            /** @var string[] $armChunks */
            $armChunks = [$pa->initCheck && $cd->initChecked($prop) ? $this->emitInitReadCheck($objPtr, $cd, $prop, $cd->propertyOffset($prop), '') : ''];
            $armChunks[] = $this->emitFixedPropLoad($objPtr, $cd, $prop);
            $armChunks[] = '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $armChunks[] = '  br label %' . $end . "\n";
            $arm = \implode('', $armChunks);
            $key = $this->canonArm($arm);
            if (isset($armSeen[$key])) {
                $switchChunks[] = '    i64 ' . (string)$cd->classId . ', label %' . $armSeen[$key] . "\n";
                continue;
            }
            $armSeen[$key] = $lbl;
            $switchChunks[] = '    i64 ' . (string)$cd->classId . ', label %' . $lbl . "\n";
            $bodyChunks[] = $lbl . ":\n" . $arm;
        }
        foreach ($enumArms as $ename => $ed) {
            $lbl = $this->ssa->allocLabel('cp.enum');
            $switchChunks[] = '    i64 ' . (string)$ed->classId . ', label %' . $lbl . "\n";
            $bodyChunks[] = $lbl . ":\n";
            $bodyChunks[] = $this->emitEnumCellPropLoad($objPtr, $ename, $ed, $prop);
            $bodyChunks[] = '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $bodyChunks[] = '  br label %' . $end . "\n";
        }
        foreach ($magic as $cname => $declCls) {
            $lbl = $this->ssa->allocLabel('cp.magic');
            $switchChunks[] = '    i64 ' . (string)$this->classes[$cname]->classId . ', label %' . $lbl . "\n";
            $bodyChunks[] = $lbl . ":\n";
            $bodyChunks[] = $this->emitMagicGetCell($declCls, $objPtr, $prop);
            $bodyChunks[] = '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $bodyChunks[] = '  br label %' . $end . "\n";
        }
        $switchChunks[] = "  ]\n";
        $outChunks[] = \implode('', $switchChunks);
        $outChunks[] = \implode('', $bodyChunks);
        $outChunks[] = $def . ":\n";
        if ($hasBag) {
            $outChunks[] = $this->emitBagReadByClassId($pa, $objPtr);
        } else {
            $this->rt->needsTagged = true;
            if ($pa->initCheck) { $outChunks[] = $this->emitUndefinedProp($objPtr, $prop); }
            $bn = $this->ssa->allocReg();
            $outChunks[] = '  ' . $bn . " = call i64 @__manticore_box_null()\n";
            $this->lastValue = $bn;
        }
        $outChunks[] = '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        $outChunks[] = '  br label %' . $end . "\n";
        $outChunks[] = $end . ":\n";
        $r = $this->ssa->allocReg();
        $outChunks[] = '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        // Every arm above stored a boxed cell.
        $this->markCellOpaque($r);
        return \implode('', $outChunks);
    }

    /** Whether any NON-enum class declares (or inherits) `$method`. Gates the
     *  cell-receiver ordinal unbox: an enum method's `$this` is an ordinal, and
     *  that repr is only safe when no object candidate shares the name. */
    private function nonEnumDeclares(string $method): bool
    {
        foreach ($this->methodHolders($method) as $cn => $_decl) {
            if (!isset($this->enums[$cn])) { return true; }
        }
        return false;
    }

    /** Whether ANY class in the table declares (or inherits) `$method`. */
    private function anyClassDeclares(string $method): bool
    {
        return $this->methodHolders($method) !== [];
    }

    /**
     * Classes whose instances answer `$prop` through a magic method instead of a
     * slot: they do not declare `$prop`, but they or an ancestor declare
     * `$method`. Keyed by the CONCRETE class — its class_id is what the runtime
     * switch matches — mapping to the class that actually DECLARES the method,
     * which is the symbol to call.
     *
     * This is what lifts the "statically known receiver" limit: the typed path
     * has always routed an undeclared property through __get/__set, but an
     * erased receiver had no arm and fell through to a bag read (or a raw slot-16
     * load) instead.
     *
     * A bag class is EXCLUDED. php consults the dynamic property first and only
     * reaches __get when the name is absent; the bag read here has no "absent"
     * answer to branch on, so keeping the existing bag behaviour is the honest
     * choice rather than silently preferring the magic method.
     *
     * @return array<string,string>
     */
    private function magicPropHolders(string $prop, string $method): array
    {
        $key = $prop . '|' . $method;
        if (isset($this->magicPropertyHoldersCache[$key])) {
            return $this->magicPropertyHoldersCache[$key];
        }
        $holders = [];
        foreach ($this->methodHolders($method) as $cn => $decl) {
            $cd = $this->classes[$cn];
            if ($cd->propertyOffset($prop) >= 0) { continue; }
            if ($cd->isStruct || $cd->usesBag()) { continue; }
            if ($this->isClosureClass($cn) || $this->isEnumClass($cn)) { continue; }
            $holders[$cn] = $decl;
        }
        $this->magicPropertyHoldersCache[$key] = $holders;
        return $holders;
    }

    /**
     * Concrete classes whose `$prop` carries a `$which` ('get' / 'set') hook, keyed by class — its class_id is what an
     * erased or union receiver's switch matches — mapping to the hook's symbol (inherited hooks are copied down, so a
     * subclass maps to the hook it runs). A hook stands in for the slot, so these arms win over the fixed-slot ones.
     *
     * @return array<string,string>
     */
    private function hookPropHolders(string $prop, string $which): array
    {
        $key = $prop . '|' . $which;
        if (isset($this->hookPropertyHoldersCache[$key])) {
            return $this->hookPropertyHoldersCache[$key];
        }
        $holders = [];
        foreach ($this->classes as $cd) {
            $sym = $cd->propHooks[$prop][$which] ?? '';
            if ($sym !== '') { $holders[$cd->name] = $sym; }
        }
        $this->hookPropertyHoldersCache[$key] = $holders;
        return $holders;
    }

    /**
     * @param ClassDef[] $fixed
     * @param array<string,string> $hooks
     * @return ClassDef[] the fixed-slot holders whose slot no hook replaces
     */
    private static function withoutHooked(array $fixed, array $hooks): array
    {
        if ($hooks === []) { return $fixed; }
        $keep = [];
        foreach ($fixed as $cd) {
            if (!isset($hooks[$cd->name])) { $keep[] = $cd; }
        }
        return $keep;
    }

    /** A get-hook arm of the shared erased reader: `$sym($obj)`, its typed result boxed to a cell (the reader's contract). lastValue ← the cell. */
    private function emitHookGetCell(string $objPtr, string $sym): string
    {
        $oi = $this->ssa->allocReg();
        $out = '  ' . $oi . ' = ptrtoint ptr ' . $objPtr . " to i64\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @manticore_' . $this->mangle($sym) . '(i64 ' . $oi . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out . $this->hookResultAs($sym, Type::cell());
    }

    /**
     * The get hook `$sym` returned its own (possibly narrowed) return type in lastValue; a read typed `$want` as a cell
     * (a `int|string` property, an erased reader) gets it boxed, a float comes back as a double.
     */
    private function hookResultAs(string $sym, Type $want): string
    {
        $rt = $this->sigs->returnType[$sym] ?? Type::cell();
        $out = '';
        if ($rt->kind === Type::KIND_FLOAT) {
            $d = $this->ssa->allocReg();
            $out .= '  ' . $d . ' = bitcast i64 ' . $this->lastValue . " to double\n";
            $this->lastValue = $d;
            $this->lastValueType = 'double';
        }
        if ($want->kind === Type::KIND_CELL && $rt->kind !== Type::KIND_CELL && $rt->kind !== Type::KIND_UNKNOWN) {
            $out .= $this->boxToCell($rt);
        }
        return $out;
    }

    /**
     * Load `$prop` from `$objPtr` at `$cd`'s fixed slot and box it to a tagged
     * cell by the slot's declared type (an untyped / cell slot already holds a
     * cell → passthrough). lastValue ← the cell.
     */
    /** Does {@see emitFixedPropLoad} hand back a borrow of the slot (else a fresh cellified copy of a typed array)? */
    private function fixedPropLoadBorrows(ClassDef $cd, string $prop): bool
    {
        $pt = $cd->propertyTypes[$prop] ?? null;
        if ($pt !== null && $this->isEnumType($pt)) { return true; }
        if (($cd->propertyArrayHinted[$prop] ?? false) && ($pt === null || $pt->kind === Type::KIND_UNKNOWN)) { return true; }
        return $pt === null || $pt->kind !== Type::KIND_ARRAY || $this->boxRawValueBorrows($pt);
    }

    private function emitFixedPropLoad(string $objPtr, ClassDef $cd, string $prop): string
    {
        $off = $cd->propertyOffset($prop);
        $pt = $cd->propertyTypes[$prop] ?? null;
        $gep = $this->ssa->allocReg();
        $out = '  ' . $gep . ' = getelementptr inbounds i8, ptr ' . $objPtr
             . ', i64 ' . (string)$off . "\n";
        $out .= $this->emitSlotLoad($gep, $cd, $prop, $pt ?? Type::unknown());
        $ld = $this->lastValue;
        // This caller's contract is a TAGGED CELL, and two slot shapes are ones
        // boxRawValue deliberately hands back RAW (its other caller wants that):
        //  - an ENUM slot holds an ORDINAL, passed through so a TYPED consumer can
        //    index the case tables; an erased reader needs the singleton, or
        //    `$e->s === Suit::Spades` compares an ordinal against a cell.
        //  - a bare `array` hint erases its element to UNKNOWN, and an unknown is
        //    passed through as if already boxed — so the raw buffer pointer got
        //    var_dumped as a double, float(2.1490356046E-314).
        if ($pt !== null && $this->isEnumType($pt)) {
            $this->rt->needsTagged = true;
            $pp = '';
            $out .= $this->emitEnumSingletonPtr((string)$pt->class, $ld, $pp);
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_box_object(ptr ' . $pp . ")\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            return $out;
        }
        if (($cd->propertyArrayHinted[$prop] ?? false)
            && ($pt === null || $pt->kind === Type::KIND_UNKNOWN)) {
            $this->rt->needsTagged = true;
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = inttoptr i64 ' . $ld . " to ptr\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_box_array(ptr ' . $p . ")\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            return $out;
        }
        $out .= $this->boxRawValue($ld, $pt);
        if ($pt !== null && $pt->kind === Type::KIND_CELL && $this->propMayHoldRef(null, $cd, $prop)) {
            $this->rt->needsTagged = true;
            $d = $this->ssa->allocReg();
            $out .= '  ' . $d . ' = call i64 @__manticore_deref(i64 ' . $this->lastValue . ")\n";
            $this->propagateCellProvenance($this->lastValue, $d);
            $this->lastValue = $d;
        }
        return $out;
    }

    /**
     * The bag read for a receiver whose class is only known at runtime: dispatch
     * on class_id over the classes that ACTUALLY have a bag, each at its OWN
     * offset, and answer a null cell for anything else.
     *
     * The unconditional version read stdClass's offset on whatever arrived. On a
     * bag-less object that slot is a declared property, so `isset($p->undeclared)`
     * with an erased `$p` handed `int $real` to __mir_array_get_str as an assoc
     * pointer and SIGSEGV'd.
     */
    private function emitBagReadByClassId(PropertyAccess_ $pa, string $objPtr): string
    {
        return $this->emitBagReadByName($pa->property, $objPtr, $pa->initCheck);
    }

    /** The bag read judged by NAME alone — everything {@see emitBagReadByClassId}
     *  ever used from its node. Split out so the whole dispatch can be lifted
     *  into a helper that has a `%obj` pointer and no node at all. */
    private function emitBagReadByName(string $prop, string $objPtr, bool $check = false): string
    {
        $bagCds = [];
        foreach ($this->bagClassNames() as $name) {
            if (isset($this->classes[$name])) { $bagCds[] = $this->classes[$name]; }
        }
        $this->rt->needsTagged = true;
        if ($bagCds === []) {
            $out = $check ? $this->emitUndefinedProp($objPtr, $prop) : '';
            $bn = $this->ssa->allocReg();
            $out .= '  ' . $bn . " = call i64 @__manticore_box_null()\n";
            $this->lastValue = $bn;
            $this->lastValueType = 'i64';
            return $out;
        }
        $res = $this->ssa->allocReg();
        $out = '  ' . $res . " = alloca i64\n";
        $out .= $this->emitLoadClassId($objPtr);
        $cid = $this->classIdReg;
        $end = $this->ssa->allocLabel('bagr.end');
        $def = $this->ssa->allocLabel('bagr.default');
        /** @var string[] $switchChunks */
        $switchChunks = ['  switch i64 ' . $cid . ', label %' . $def . " [\n"];
        /** @var string[] $bodyChunks */
        $bodyChunks = [];
        $kid = $this->pool->intern($prop);
        foreach ($bagCds as $cd) {
            $lbl = $this->ssa->allocLabel('bagr.case');
            $switchChunks[] = '    i64 ' . (string)$cd->classId . ', label %' . $lbl . "\n";
            $bodyChunks[] = $lbl . ":\n";
            $g = $this->ssa->allocReg();
            $bodyChunks[] = '  ' . $g . ' = getelementptr inbounds i8, ptr ' . $objPtr
                           . ', i64 ' . (string)$cd->bagOffset() . "\n";
            $bi = $this->ssa->allocReg();
            $bodyChunks[] = '  ' . $bi . ' = load i64, ptr ' . $g . "\n";
            $bp = $this->ssa->allocReg();
            $bodyChunks[] = '  ' . $bp . ' = inttoptr i64 ' . $bi . " to ptr\n";
            $rv = $this->ssa->allocReg();
            $bodyChunks[] = '  ' . $rv . ' = call i64 @__mir_bag_get_str(ptr ' . $bp
                           . ', ptr ' . $this->strLitId($kid) . ")\n";
            $bodyChunks[] = '  store i64 ' . $rv . ', ptr ' . $res . "\n";
            $bodyChunks[] = '  br label %' . $end . "\n";
        }
        $switchChunks[] = "  ]\n";
        $out .= \implode('', $switchChunks) . \implode('', $bodyChunks) . $def . ":\n";
        unset($switchChunks, $bodyChunks);
        if ($check) { $out .= $this->emitUndefinedProp($objPtr, $prop); }
        $bn = $this->ssa->allocReg();
        $out .= '  ' . $bn . " = call i64 @__manticore_box_null()\n";
        $out .= '  store i64 ' . $bn . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $end . "\n";
        $out .= $end . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        // A bag element (a CELL-hinted buffer) or the boxed null.
        $this->markCellOpaque($r);
        return $out;
    }

    /** The dynamic-property bag read (`__mir_array_get_str` by name) given an
     *  already-unboxed object pointer; lastValue ← the cell value. */
    private function emitBagReadInto(PropertyAccess_ $pa, string $objPtr): string
    {
        $std = $this->classes['stdClass'] ?? null;
        $bagOff = $std === null ? 16 : $std->bagOffset();
        $out = $this->emitBagPtr($pa->object, $objPtr, $bagOff);
        $bagP = $this->bagPtrReg;
        $kid = $this->pool->intern($pa->property);
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mir_bag_get_str(ptr ' . $bagP
              . ', ptr ' . $this->strLitId($kid) . ")\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * The receiver word of an erased property read (lastValue) must be an object: php reads a
     * property of null / a scalar / an array as a warning and null; here a plain read throws
     * `Error: Attempt to read property "p" on <type>` and an isset / `??` operand
     * ({@see $propQuietRead}) reads null. Masking the word to a pointer and dispatching on its
     * class id dereferenced 0 or a payload. A raw untagged non-zero word below 2^48 is an object
     * pointer (an UNKNOWN receiver rides raw); an untagged word above it is a float. Opens a frame
     * {@see erasedRecvJoin} closes. Leaves lastValue the receiver word.
     */
    private function erasedRecvGuard(PropertyAccess_ $pa): string
    {
        $out = $this->coerceToI64();
        $w = $this->lastValue;
        $quiet = $this->propQuietRead === $pa;
        if ($quiet) { $this->propQuietRead = null; }
        $istag = $this->ssa->allocReg();
        $sh = $this->ssa->allocReg();
        $nib = $this->ssa->allocReg();
        $zero = $this->ssa->allocReg();
        $out .= '  ' . $istag . ' = icmp ugt i64 ' . $w . ", -4503599627370496\n";
        $out .= '  ' . $sh . ' = lshr i64 ' . $w . ", 48\n";
        $out .= '  ' . $nib . ' = and i64 ' . $sh . ", 15\n";
        $out .= '  ' . $zero . ' = icmp eq i64 ' . $w . ", 0\n";
        $isNull = $this->erOr($this->erTag($istag, $nib, \Compile\MemoryAbi::CELL_TAG_NULL, $out), $zero, $out);
        $isInt = $this->erOr($this->erTag($istag, $nib, \Compile\MemoryAbi::CELL_TAG_INT, $out),
            $this->erTag($istag, $nib, \Compile\MemoryAbi::CELL_TAG_BIGINT, $out), $out);
        $isStr = $this->erTag($istag, $nib, \Compile\MemoryAbi::CELL_TAG_PTR, $out);
        $isBool = $this->erTag($istag, $nib, \Compile\MemoryAbi::CELL_TAG_BOOL, $out);
        $bit = $this->ssa->allocReg();
        $one = $this->ssa->allocReg();
        $isT = $this->ssa->allocReg();
        $isF = $this->ssa->allocReg();
        $big = $this->ssa->allocReg();
        $rawF = $this->ssa->allocReg();
        $out .= '  ' . $bit . ' = and i64 ' . $w . ", 1\n";
        $out .= '  ' . $one . ' = icmp eq i64 ' . $bit . ", 1\n";
        $out .= '  ' . $isT . ' = and i1 ' . $isBool . ', ' . $one . "\n";
        $out .= '  ' . $isF . ' = xor i1 ' . $isT . ', ' . $isBool . "\n";
        // untagged and past the 48-bit pointer range: a raw double
        $out .= '  ' . $big . ' = icmp uge i64 ' . $w . ", 281474976710656\n";
        $out .= '  ' . $rawF . ' = select i1 ' . $istag . ', i1 false, i1 ' . $big . "\n";
        $isFloat = $this->erOr($rawF, $this->erTag($istag, $nib, \Compile\MemoryAbi::CELL_TAG_FLOAT, $out), $out);
        $isArr = $this->erTag($istag, $nib, \Compile\MemoryAbi::CELL_TAG_ARRAY, $out);
        $head = 'Attempt to read property "' . $pa->property . '" on ';
        $arms = [[$isNull, $head . 'null'], [$isInt, $head . 'int'], [$isStr, $head . 'string'],
            [$isT, $head . 'true'], [$isF, $head . 'false'], [$isFloat, $head . 'float'], [$isArr, $head . 'array']];
        if (!$quiet) {
            $out .= $this->emitColdRaise($arms, 'Error');
            $this->erRecvNul[] = '';
            $this->erRecvSlot[] = '';
        } else {
            $any = $arms[0][0];
            for ($i = 1; $i < \count($arms); $i++) { $any = $this->erOr($any, $arms[$i][0], $out); }
            $slot = $this->ssa->allocReg();
            $nul = $this->ssa->allocLabel('erq.null');
            $go = $this->ssa->allocLabel('erq.read');
            $out .= '  ' . $slot . " = alloca i64\n";
            $out .= '  br i1 ' . $any . ', label %' . $nul . ', label %' . $go . "\n" . $go . ":\n";
            $this->erRecvNul[] = $nul;
            $this->erRecvSlot[] = $slot;
        }
        $this->lastValue = $w;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** i1: the word is tagged `$tag` ({@see erasedRecvGuard}). */
    private function erTag(string $istag, string $nib, int $tag, string &$out): string
    {
        $c = $this->ssa->allocReg();
        $a = $this->ssa->allocReg();
        $out .= '  ' . $c . ' = icmp eq i64 ' . $nib . ', ' . (string)$tag . "\n";
        $out .= '  ' . $a . ' = and i1 ' . $istag . ', ' . $c . "\n";
        return $a;
    }

    private function erOr(string $a, string $b, string &$out): string
    {
        $o = $this->ssa->allocReg();
        $out .= '  ' . $o . ' = or i1 ' . $a . ', ' . $b . "\n";
        return $o;
    }

    /** Close the frame {@see erasedRecvGuard} opened: a quiet read joins its null arm here. */
    private function erasedRecvJoin(string $out): string
    {
        $nul = \array_pop($this->erRecvNul) ?? '';
        $slot = \array_pop($this->erRecvSlot) ?? '';
        if ($nul === '') { return $out; }
        $out .= $this->coerceToI64();
        $end = $this->ssa->allocLabel('erq.end');
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n  br label %" . $end . "\n";
        $out .= $nul . ":\n  store i64 " . (string)\Compile\MemoryAbi::CELL_NULL . ', ptr ' . $slot . "\n  br label %" . $end . "\n";
        $v = $this->ssa->allocReg();
        $out .= $end . ":\n  " . $v . ' = load i64, ptr ' . $slot . "\n";
        $this->lastValue = $v;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `$x->prop` where `$x` is KIND_UNKNOWN. Recover the runtime class from the
     * object's class_id and read `$prop` at its REAL per-holder offset, BOXED by
     * that slot's declared type so the result is a self-describing tagged cell
     * (var_dump / echo dispatch on the tag; a raw load would render a string
     * slot as its pointer-as-int). `cellToPtr` normalises both a raw obj ptr and
     * a boxed-obj cell. Replaces the old blind offset-16 read (correct only for a
     * single-property class). A class_id with no fixed holder reads its bag, or
     * answers a null cell.
     */
    private function emitRawPropByClassId(PropertyAccess_ $pa): string
    {
        $prop = $pa->property;
        $fixed = $this->fixedPropertyHolders($prop);
        // Property overloading on an ERASED receiver — see magicPropHolders.
        $magic = $this->magicPropHolders($prop, '__get');
        // A get hook answers for its class, as on the typed path.
        $hooks = $this->hookPropHolders($prop, 'get');
        $fixed = self::withoutHooked($fixed, $hooks);
        // a hook arm hands back a +1: then the read is fresh and the slot arms take one too
        $fresh = $this->own->hookFreshRead($pa);
        $out = $this->emitNode($pa->object);
        $out .= $this->erasedRecvGuard($pa);
        $out .= $this->cellToPtr();
        $objPtr = $this->lastValue;
        // No class declares `$prop`: only a bag object can hold it; anything else
        // reads an undefined property — null, never the first field of the object.
        if (\count($fixed) === 0 && $magic === [] && $hooks === []) {
            return $out . $this->emitBagReadByName($prop, $objPtr, $pa->initCheck);
        }
        // Even a single holder is read through the class_id switch: the receiver
        // may be any class, and a holder's offset can lie past the end of a
        // smaller object (`$e->errorInfo` on a ValueError read PDOException's slot).
        // NO unconditional shortcut for a single magic holder: the receiver is
        // ERASED, so "one class declares __get" says nothing about the class in
        // hand. Calling it anyway ran Ovl::__get with a Plain2 `$this` and read
        // that object's slot 0 as an array. Always dispatch on class_id.
        // Dispatch on class_id: each holder reads (and boxes) its OWN slot. The switch is
        // the shared per-name reader, not a copy per site: one symfony-demo closure read
        // ~40 erased properties and spliced 25 MB of `__get` arms.
        $sym = $this->cellPropReadHelperFor($prop, $fresh, $pa->initCheck);
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 ' . $sym . '(ptr ' . $objPtr . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        $this->markCellOpaque($r);
        return $out;
    }

    /**
     * An erased-receiver read answers a boxed CELL. A property PATH narrowed by
     * `instanceof` types the node OBJ, and its consumers dereference the word as
     * a raw pointer: strip the tag here, at the producer, as the typed read does.
     */
    private function unboxNarrowedObjRead(PropertyAccess_ $pa, string $out): string
    {
        if ($pa->type->kind !== Type::KIND_OBJ) { return $out; }
        $masked = $this->ssa->allocReg();
        $out .= '  ' . $masked . ' = and i64 ' . $this->lastValue . ", 281474976710655\n";
        $this->lastValue = $masked;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * The ADDRESS of `$prop` as i64 in lastValue, for a receiver whose layout
     * is not statically knowable; null when NO class in the module declares
     * `$prop`, since then there is no slot to point at and the caller must fall
     * back to a value copy.
     *
     * The address twin of {@see emitRawPropByClassId}. A by-ref RETURN of
     * `$this->prop` out of a closure that `Closure::bind` rebinds to a foreign
     * scope needs a real slot address — the static offset there is the slot-16
     * guess, and handing THAT out as an alias corrupts an unrelated field.
     */
    private function emitPropAddrByClassId(Node $objExpr, string $prop): ?string
    {
        $fixed = [];
        foreach ($this->classes as $cd) {
            if ($cd->propertyOffset($prop) >= 0) { $fixed[] = $cd; }
        }
        if ($fixed === []) { return null; }
        $out = $this->emitNode($objExpr);
        $out .= $this->cellToPtr();
        return $out . $this->emitPropAddrByClassIdPtr($this->lastValue, $prop, true);
    }

    /** {@see emitPropAddrByClassId} for an object pointer already in hand.
     *  `$mark`: the address is taken to WRITE through (a reference), so the
     *  slot counts as initialized from here on. */
    private function emitPropAddrByClassIdPtr(string $objPtr, string $prop, bool $mark = false): string
    {
        $fixed = [];
        foreach ($this->classes as $cd) {
            if ($cd->propertyOffset($prop) >= 0) { $fixed[] = $cd; }
        }
        $out = '';
        // One holder → its real offset, no dispatch.
        if (\count($fixed) === 1) {
            $g = $this->ssa->allocReg();
            $out .= '  ' . $g . ' = getelementptr inbounds i8, ptr ' . $objPtr
                  . ', i64 ' . (string)$fixed[0]->propertyOffset($prop) . "\n";
            if ($mark) { $out .= $this->emitInitMark($objPtr, $fixed[0], $prop, $fixed[0]->propertyOffset($prop)); }
            $addr = $this->ssa->allocReg();
            $out .= '  ' . $addr . ' = ptrtoint ptr ' . $g . " to i64\n";
            $this->lastValue = $addr;
            $this->lastValueType = 'i64';
            return $out;
        }
        $out .= $this->emitLoadClassId($objPtr);
        $cid = $this->classIdReg;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $end = $this->ssa->allocLabel('pad.end');
        $def = $this->ssa->allocLabel('pad.default');
        $switch = '  switch i64 ' . $cid . ', label %' . $def . " [\n";
        $bodies = '';
        foreach ($fixed as $cd) {
            $lbl = $this->ssa->allocLabel('pad.case');
            $switch .= '    i64 ' . (string)$cd->classId . ', label %' . $lbl . "\n";
            $bodies .= $lbl . ":\n";
            $g = $this->ssa->allocReg();
            $bodies .= '  ' . $g . ' = getelementptr inbounds i8, ptr ' . $objPtr
                     . ', i64 ' . (string)$cd->propertyOffset($prop) . "\n";
            if ($mark) { $bodies .= $this->emitInitMark($objPtr, $cd, $prop, $cd->propertyOffset($prop)); }
            $gi = $this->ssa->allocReg();
            $bodies .= '  ' . $gi . ' = ptrtoint ptr ' . $g . " to i64\n";
            $bodies .= '  store i64 ' . $gi . ', ptr ' . $res . "\n";
            $bodies .= '  br label %' . $end . "\n";
        }
        $switch .= "  ]\n";
        $out .= $switch . $bodies;
        // A class_id no holder matches keeps the historical slot-16 address.
        $out .= $def . ":\n";
        $dg = $this->ssa->allocReg();
        $out .= '  ' . $dg . ' = getelementptr inbounds i8, ptr ' . $objPtr . ", i64 16\n";
        $dgi = $this->ssa->allocReg();
        $out .= '  ' . $dgi . ' = ptrtoint ptr ' . $dg . " to i64\n";
        $out .= '  store i64 ' . $dgi . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $end . "\n";
        $out .= $end . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `$cell->prop = v` on a receiver whose static class is erased (a `mixed`
     * value, a `new $cls()` result, a classless dynamic-name store). Store mirror
     * of {@see emitCellPropertyRead}: recover the runtime class from the object's
     * class_id and write `$prop`'s REAL per-holder slot in that slot's declared
     * repr. Replaces the old blind offset-16 store — writing a scalar slot as a
     * bag pointer, a wild write / SIGSEGV. A class_id matching no fixed holder
     * falls back to the dynamic bag (stdClass) or a no-op — never slot 16.
     */
    private function emitCellStoreProperty(\Compile\Mir\StoreProperty $n): string
    {
        $prop = $n->property;
        $fixed = $this->fixedPropertyHolders($prop);
        $hasBag = $this->bagClassNames() !== [];
        $out = $this->emitObjPtrOf($n->object);
        $objPtr = $this->lastValue;
        if (($prop === 'name' || $prop === 'value') && $this->enums !== [] && $n->object->kind === Node::KIND_LOAD_LOCAL) {
            $out .= $this->emitEnumWriteGuard($n->object, $objPtr, $prop);
        }
        // Evaluate the RHS once; keep both a boxed-cell form (for cell slots) and
        // the payload retained once (the object takes an owning reference — only
        // one arm runs at runtime, so a single retain is correct).
        $out .= $this->emitNode($n->value);
        $out .= $this->coerceToI64();
        $raw = $this->lastValue;
        $out .= $this->rcRetainByType($n->value, $raw, $n->value->type, 4);
        // An already-boxed cell names no rc kind for the retain above; a cell
        // slot owns what it holds (its class drop gives it back), so a
        // borrowed one takes its count by tag.
        if ($n->value->type->kind === Type::KIND_CELL) {
            $this->lastValue = $raw;
            $this->lastValueType = 'i64';
            $out .= $this->retainCellPayload($n->value);
        }
        $this->lastValue = $raw;
        $this->lastValueType = 'i64';
        $out .= $this->boxToCell($n->value->type, $n->value);
        $cellVal = $this->lastValue;
        // Property overloading on an ERASED receiver: a class that declares
        // __set but not $prop takes the write through the method.
        $magic = $this->magicPropHolders($prop, '__set');
        $within = '';
        if ($n->object->type->kind === Type::KIND_OBJ) {
            $within = $this->holdersWithin(\ltrim((string)($n->object->type->class ?? ''), '\\'),
                                           $fixed, $magic, $hasBag);
        }
        // No known holder → __set, bag store (stdClass), or drop; never offset-16.
        // A set hook replaces the store for its class (a virtual property has no slot): only the shared writer has those arms.
        $setHooked = $this->hookPropHolders($prop, 'set') !== [];
        if (\count($fixed) === 0 && $magic === [] && !$setHooked) {
            if ($hasBag) { $out .= $this->emitCellBagStore($n, $objPtr, $cellVal); }
            $this->lastValue = $cellVal;
            $this->lastValueType = 'i64';
            return $out;
        }
        // Single holder and no bag anywhere → the cell can only be that class.
        // Not after a narrowing: one holder AMONG the subtypes does not mean
        // every subtype holds the slot, and the class_id default is what keeps
        // a store into one that does not off a foreign offset.
        if ($within === '' && \count($fixed) === 1 && !$hasBag && $magic === [] && !$setHooked) {
            $out .= $this->emitCellSlotStoreDropping($objPtr, $fixed[0], $prop, $cellVal, true, true, true);
            $this->lastValue = $cellVal;
            $this->lastValueType = 'i64';
            return $out;
        }
        // NO unconditional shortcut for a single magic holder — the receiver is
        // ERASED, so one declarer says nothing about the class in hand. Always
        // dispatch on class_id — through the shared writer, as reads already do
        // ({@see cellPropertyReadHelper}): the switch spliced into every site put
        // 11k DOMNode/SimpleXMLElement __set arms into php-cs-fixer.
        $out .= '  call void ' . $this->cellPropertyWriteHelper($prop, $within, true, true)
              . '(ptr ' . $objPtr . ', i64 ' . $cellVal . ")\n";
        $this->lastValue = $cellVal;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** An enum case reached through an erased carrier is read-only: its
     *  singleton is told by the sentinel at `data-8`, and the write raises php's Error. */
    private function emitEnumWriteGuard(Node $recv, string $objPtr, string $prop): string
    {
        $mp = $this->ssa->allocReg();
        $out = '  ' . $mp . ' = getelementptr inbounds i8, ptr ' . $objPtr . ", i64 -8\n";
        $mw = $this->ssa->allocReg();
        $out .= '  ' . $mw . ' = load i64, ptr ' . $mp . "\n";
        $isEnum = $this->ssa->allocReg();
        $out .= '  ' . $isEnum . ' = icmp eq i64 ' . $mw . ', ' . (string)\Compile\MemoryAbi::ENUM_TAG_MAGIC . "\n";
        $thr = $this->ssa->allocLabel('enum.ro');
        $ok = $this->ssa->allocLabel('enum.rw');
        $out .= '  br i1 ' . $isEnum . ', label %' . $thr . ', label %' . $ok . "\n" . $thr . ":\n";
        $saved = $this->lastValue;
        $savedT = $this->lastValueType;
        $msg = new \Compile\Mir\Concat(
            new \Compile\Mir\Concat(
                new \Compile\Mir\StringConst('Cannot modify readonly property ', Type::string_()),
                new \Compile\Mir\Call('get_class', [$recv], Type::string_()),
            ),
            new \Compile\Mir\StringConst('::$' . $prop, Type::string_()),
        );
        $out .= $this->emitNode(new \Compile\Mir\Throw_(
            new \Compile\Mir\NewObj('Error', [
                $msg,
                new \Compile\Mir\IntConst(0, Type::int_()),
                new \Compile\Mir\NullConst(Type::obj('Throwable')),
            ], Type::obj('Error')),
            Type::void(),
        ));
        $out .= '  br label %' . $ok . "\n" . $ok . ":\n";
        $this->lastValue = $saved;
        $this->lastValueType = $savedT;
        return $out;
    }

    /**
     * {@see emitCellSlotStore} that gives the OLD slot value back after the new one is in:
     * a raw rc slot by its flavor (`$dropRaw`, the by-ref write-back's rule), a boxed CELL slot
     * by tag (`$dropBoxed`; it owns what it holds). A slot a `&` promoted is not dropped:
     * its word is a REF cell, not the value.
     */
    /** `$setHook($obj, $value)` with the boxed `$cellVal` unboxed to the hook's `$value` type; the hook borrows, so the
     *  count the site took for the store goes back. */
    private function emitCellHookSet(string $obj, ClassDef $cd, string $prop, string $setHook, string $cellVal): string
    {
        $this->rt->needsRc = true;
        $pt = $this->sigs->paramTypes[$setHook][1] ?? ($cd->propertyTypes[$prop] ?? Type::cell());
        $this->lastValue = $cellVal;
        $this->lastValueType = 'i64';
        $out = $this->unboxCellToType($pt);
        $arg = $this->lastValue;
        if ($this->lastValueType === 'double') {
            $bits = $this->ssa->allocReg();
            $out .= '  ' . $bits . ' = bitcast double ' . $arg . " to i64\n";
            $arg = $bits;
        }
        $thisI = $this->ssa->allocReg();
        $res = $this->ssa->allocReg();
        $out .= '  ' . $thisI . ' = ptrtoint ptr ' . $obj . " to i64\n";
        $out .= '  ' . $res . ' = call i64 @manticore_' . $this->mangle($setHook)
               . '(i64 ' . $thisI . ', i64 ' . $arg . ")\n";
        return $out . '  call void @__mir_cell_drop(i64 ' . $cellVal . ")\n";
    }

    private function emitCellSlotStoreDropping(string $obj, ClassDef $cd, string $prop, string $cellVal, bool $dropRaw, bool $dropBoxed, bool $owned, bool $runHook = true): string
    {
        // A user-level store ($dropBoxed) into a property with a set hook runs the
        // hook, as the class-typed path does; the caller's retain of the value
        // goes back, since the hook borrows its argument.
        // unserialize restores the slot itself, as php does: no hook there.
        $setHook = $dropBoxed && $runHook && !\str_starts_with($this->frame->name, '__mc_unser_set')
            ? ($cd->propHooks[$prop]['set'] ?? '') : '';
        if ($setHook !== '') {
            return $this->emitCellHookSet($obj, $cd, $prop, $setHook, $cellVal);
        }
        $oldSlot = '';
        $oldFlavor = '';
        $spt = $cd->propertyTypes[$prop] ?? null;
        if ($spt !== null && $cd->propertyWidth($prop) === 8) {
            if ($this->cellPropBoxed($spt, $cd->name, $prop)) {
                if ($dropBoxed && !$this->propMayHoldRef(null, $cd, $prop)) { $oldFlavor = 'cell'; }
            } elseif ($dropRaw && ($spt->kind !== Type::KIND_ARRAY || !$this->boxRawValueBorrows($spt))) {
                $oldFlavor = $this->discardReleaseFlavor($spt);
            }
        }
        $out = '';
        if ($oldFlavor !== '') {
            $og = $this->ssa->allocReg();
            $oldSlot = $this->ssa->allocReg();
            $out .= '  ' . $og . ' = getelementptr inbounds i8, ptr ' . $obj . ', i64 ' . (string)$cd->propertyOffset($prop) . "\n";
            $out .= '  ' . $oldSlot . ' = load i64, ptr ' . $og . "\n";
        }
        // A slot holding a REF cell stores through its box. A store that hands over a count ($owned) is the
        // class-typed store: the box takes it and drops its old value. A by-ref write-back / relocated buffer hands
        // none: the box's count moved into the temp and comes back, so nothing is dropped (it may be freed already).
        $thruDone = '';
        if ($spt !== null && $spt->kind === Type::KIND_CELL && $this->propMayHoldRef(null, $cd, $prop)) {
            $tg = $this->ssa->allocReg();
            $out .= '  ' . $tg . ' = getelementptr inbounds i8, ptr ' . $obj . ', i64 ' . (string)$cd->propertyOffset($prop) . "\n";
            $this->rt->needsRefCells = true;
            if (!$owned) {
                $out .= $this->emitInitMark($obj, $cd, $prop, $cd->propertyOffset($prop));
                $out .= $this->refSlotTargetIr($tg);
                return $out . '  store i64 ' . $cellVal . ', ptr ' . $this->lastValue . "\n";
            }
            $wt = $this->ssa->allocReg();
            $plain = $this->ssa->allocLabel('pw.plain');
            $thruDone = $this->ssa->allocLabel('pw.thru');
            $out .= '  ' . $wt . ' = call i1 @__mir_ref_slot_store(ptr ' . $tg . ', i64 ' . $cellVal . ")\n"
                . '  br i1 ' . $wt . ', label %' . $thruDone . ', label %' . $plain . "\n" . $plain . ":\n";
        }
        $out .= $this->emitCellSlotStore($obj, $cd, $prop, $cellVal);
        if ($oldSlot !== '') { $out .= $this->rcReleaseReg($oldSlot, $oldFlavor); }
        if ($thruDone !== '') { $out .= '  br label %' . $thruDone . "\n" . $thruDone . ":\n"; }
        return $out;
    }

    /** lastValue = where the value of slot `$g` lives: the box of the REF cell it holds, else the slot. */
    private function refSlotTargetIr(string $g): string
    {
        $w = $this->ssa->allocReg();
        $hi = $this->ssa->allocReg();
        $isCell = $this->ssa->allocReg();
        $tag = $this->ssa->allocReg();
        $isTag = $this->ssa->allocReg();
        $isRef = $this->ssa->allocReg();
        $pay = $this->ssa->allocReg();
        $box = $this->ssa->allocReg();
        $to = $this->ssa->allocReg();
        $this->lastValue = $to;
        $this->lastValueType = 'ptr';
        return '  ' . $w . ' = load i64, ptr ' . $g . "\n"
            . '  ' . $isCell . ' = icmp ugt i64 ' . $w . ', ' . (string)\Compile\MemoryAbi::CELL_TAGGED_MIN . "\n"
            . '  ' . $hi . ' = lshr i64 ' . $w . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_SHIFT . "\n"
            . '  ' . $tag . ' = and i64 ' . $hi . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_MASK . "\n"
            . '  ' . $isTag . ' = icmp eq i64 ' . $tag . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_REF . "\n"
            . '  ' . $isRef . ' = and i1 ' . $isCell . ', ' . $isTag . "\n"
            . '  ' . $pay . ' = and i64 ' . $w . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n"
            . '  ' . $box . ' = inttoptr i64 ' . $pay . " to ptr\n"
            . '  ' . $to . ' = select i1 ' . $isRef . ', ptr ' . $box . ', ptr ' . $g . "\n";
    }

    /** Store the already-boxed `$cellVal` into `$cd`'s fixed `$prop` slot, in the
     *  slot's declared repr: a cell-boxed slot keeps the cell; a raw slot unboxes
     *  it (int/bool/string/obj/array/enum), a float slot to its bit pattern. */
    private function emitCellSlotStore(string $objPtr, ClassDef $cd, string $prop, string $cellVal): string
    {
        $pt = $cd->propertyTypes[$prop] ?? Type::cell();
        $off = $cd->propertyOffset($prop);
        $gep = $this->ssa->allocReg();
        $out = '  ' . $gep . ' = getelementptr inbounds i8, ptr ' . $objPtr
             . ', i64 ' . (string)$off . "\n";
        $out .= $this->emitInitMark($objPtr, $cd, $prop, $off);
        if ($this->cellPropBoxed($pt, $cd->name, $prop)) {
            return $out . $this->emitSlotStore($gep, $cd, $prop, $cellVal);
        }
        $this->lastValue = $cellVal;
        $this->lastValueType = 'i64';
        // A bare `array` hint erased to KIND_UNKNOWN still holds a RAW pointer —
        // unbox it as an array, or the tag rides into a slot the readers deref.
        // Same rule as the class-typed store path (see slotIsArrayHinted).
        $this->unboxPropCtx = $cd->name . '::$' . $prop;
        $out .= $this->unboxCellToType(
            (!$pt->isArray() && ($cd->propertyArrayHinted[$prop] ?? false))
                ? Type::vec(Type::unknown())
                : $pt,
        );
        $this->unboxPropCtx = '';
        $val = $this->lastValue;
        if ($this->lastValueType === 'double') {
            $bits = $this->ssa->allocReg();
            $out .= '  ' . $bits . ' = bitcast double ' . $val . " to i64\n";
            $val = $bits;
        }
        return $out . $this->emitSlotStore($gep, $cd, $prop, $val);
    }

    /**
     * Evaluate a dynamic-property (bag) store's RHS and leave the BOXED cell in
     * lastValue, having taken the object's co-owning reference FIRST — on the
     * RAW pointer, because a tagged cell mis-locates the rc header.
     *
     * A fixed slot has done this since forever (emitStoreProperty's
     * `rcRetainByType`, and emitCellStoreProperty before its class_id switch);
     * the two BAG arms boxed and stored without it, so the bag held a borrowed
     * buffer. It survived exactly as long as some local still named the value:
     * `$o->k = $heapString` inside a function, with the object outliving the
     * frame, read back as whatever reused the freed buffer.
     */
    private function emitBagStoreValue(Node $value): string
    {
        $out = $this->emitNode($value);
        $k = $value->type->kind;
        if ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN) {
            $out .= $this->coerceToI64();
            $raw = $this->lastValue;
            // A fresh cell's +1 moves into the bag; only a borrow needs a count of its own.
            // `$o->$k = $stmt->value($i)` stranded every column of a PDO::FETCH_OBJ row.
            if (!$this->isFreshCellTemp($value)) { $out .= $this->byRefValueCopyRetainIr($raw); }
            $this->lastValue = $raw;
            $this->lastValueType = 'i64';
        } elseif ($k === Type::KIND_OBJ || $k === Type::KIND_ARRAY
            || $k === Type::KIND_STRING || $k === Type::KIND_UNION) {
            $out .= $this->coerceToI64();
            $raw = $this->lastValue;
            $out .= $this->rcRetainByType($value, $raw, $value->type, 4);
            $this->lastValue = $raw;
            $this->lastValueType = 'i64';
        }
        return $out . $this->boxToCell($value->type, $value);
    }

    /** Default-arm dynamic-bag store (`__mir_array_set_str` by the static prop
     *  name) for a classless receiver whose runtime class is a bag object. */
    private function emitCellBagStore(\Compile\Mir\StoreProperty $n, string $objPtr, string $cellVal): string
    {
        return $this->emitCellBagStoreByName($n->property, $objPtr, $cellVal);
    }

    /** The bag store judged by NAME alone. {@see emitBagPtr} ignores the object
     *  NODE it is handed (it works off `$objPtr`), so nothing here ever needed
     *  one — which is what lets the whole store lift into a shared writer. */
    private function emitCellBagStoreByName(string $prop, string $objPtr, string $cellVal): string
    {
        $out = $this->emitBagPtrByClassId($objPtr);
        $bagP = $this->bagPtrReg;
        $bg = $this->bagSlotReg;
        $kid = $this->pool->intern($prop);
        $nb = $this->ssa->allocReg();
        $out .= '  ' . $nb . ' = call ptr @__mir_bag_set_str(ptr ' . $bagP
              . ', ptr ' . $this->strLitId($kid) . ', i64 ' . $cellVal . ")\n";
        $out .= $this->emitReprStamp($nb, \Compile\MemoryAbi::ARRAY_REPR_CELL);
        $nbI = $this->ssa->allocReg();
        $out .= '  ' . $nbI . ' = ptrtoint ptr ' . $nb . " to i64\n";
        $out .= '  store i64 ' . $nbI . ', ptr ' . $bg . "\n";
        return $out;
    }

    /** All declared (fixed-slot) properties across every class, name => Type,
     *  collapsing a kind-disagreement across holders to a cell. The candidate
     *  map for a classless dynamic-name store/read.
     *  @return array<string, Type> */
    private function allDeclaredPropTypes(): array
    {
        $out = [];
        foreach ($this->classes as $cd) {
            foreach ($this->declaredPropTypes($cd) as $p => $pt) {
                if (!isset($out[$p])) { $out[$p] = $pt; }
                elseif ($out[$p]->kind !== $pt->kind) { $out[$p] = Type::cell(); }
            }
        }
        return $out;
    }

    /** True while emitting `$prop`'s own get/set hook — its `$this->$prop`
     *  accesses read/write the backing slot directly (no hook re-entry).
     *  @param array<string, string> $hk 'get'/'set' => the hook's fn name */
    private function insideOwnHook(array $hk): bool
    {
        return ($hk['get'] !== '' && $this->frame->name === $hk['get'])
            || ($hk['set'] !== '' && $this->frame->name === $hk['set']);
    }

    /** Emit a property get-hook call: `<hookSym>($this)` → the hooked value,
     *  coerced from the i64 carrier to `$resultType`. */
    private function emitHookGet(Node $objNode, string $hookSym, Type $resultType): string
    {
        $out = $this->emitNode($objNode);
        $out .= $this->coerceToI64();
        $thisArg = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @manticore_' . $this->mangle($hookSym)
              . '(i64 ' . $thisArg . ")\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        if (isset($this->sigs->returnType[$hookSym])) {
            // the hook's return may be narrower than the property (an `int|string` slot is a cell, a hook answering
            // only ints returns a raw int)
            return $out . $this->hookResultAs($hookSym, $resultType);
        }
        if ($resultType->kind === Type::KIND_FLOAT) {
            $rf = $this->ssa->allocReg();
            $out .= '  ' . $rf . ' = bitcast i64 ' . $reg . " to double\n";
            $this->lastValue = $rf;
            $this->lastValueType = 'double';
        }
        return $out;
    }

    /** Emit a property set-hook call: `<hookSym>($this, $value)`. The
     *  assignment expression yields the assigned value. */
    private function emitHookSet(Node $objNode, string $hookSym, Node $valueNode, string $property): string
    {
        $out = $this->emitNode($objNode);
        $out .= $this->coerceToI64();
        $thisArg = $this->lastValue;
        $out .= $this->emitNode($valueNode);
        // The hook takes `$value` in its declared type (else the property's), so a CELL
        // value (a `mixed` parameter, what ReflectionProperty::setValue passes) is
        // unboxed exactly as a plain store into the slot would.
        if ($valueNode->type->kind === Type::KIND_CELL) {
            $hpt = $this->sigs->paramTypes[$hookSym][1] ?? null;
            $pcls = $objNode->type->class ?? '';
            $propType = ($pcls !== '' && isset($this->classes[$pcls]))
                ? ($this->classes[$pcls]->propertyTypes[$property] ?? null)
                : null;
            if ($hpt !== null && ($hpt->kind === Type::KIND_STRING || $hpt->kind === Type::KIND_INT
                || $hpt->kind === Type::KIND_FLOAT || $hpt->kind === Type::KIND_BOOL)) {
                $out .= $this->coerceToI64();
                $out .= $this->unboxCellToType($hpt);
            } elseif ($this->slotIsArrayHinted($objNode, $property, $propType)) {
                $out .= $this->unboxCellToType(Type::vec(Type::unknown()));
            } elseif ($propType !== null) {
                $out .= $this->unboxCellToType($propType);
            }
        }
        $out .= $this->coerceToI64();
        $val = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @manticore_' . $this->mangle($hookSym)
              . '(i64 ' . $thisArg . ', i64 ' . $val . ")\n";
        $this->lastValue = $val;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `$e->name` / `$e->value` for an enum case reached through an ERASED
     * receiver: `$objPtr` is the untagged singleton, whose ordinal lives at +16
     * (the layout emitEnumCellSingletons writes). Same tables as
     * {@see emitEnumProp}, but the result is BOXED — every other arm of
     * {@see emitCellPropertyRead} yields a cell and the caller reads one.
     */
    private function emitEnumCellPropLoad(string $objPtr, string $ecls, \Compile\Mir\EnumDef $ed, string $prop): string
    {
        $this->rt->needsTagged = true;
        $n = (string)\count($ed->caseNames);
        $g0 = $this->ssa->allocReg();
        $out = '  ' . $g0 . ' = getelementptr i8, ptr ' . $objPtr . ", i64 16\n";
        $ord = $this->ssa->allocReg();
        $out .= '  ' . $ord . ' = load i64, ptr ' . $g0 . "\n";
        if ($prop === 'value' && $this->edBacking($ed) === 'int') {
            $gep = $this->ssa->allocReg();
            $out .= '  ' . $gep . ' = getelementptr inbounds [' . $n . ' x i64], ptr @'
                  . $this->mangle($ecls) . '__values, i64 0, i64 ' . $ord . "\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = load i64, ptr ' . $gep . "\n";
            $b = $this->ssa->allocReg();
            $out .= '  ' . $b . ' = call i64 @__manticore_box_int(i64 ' . $r . ")\n";
            $this->lastValue = $b; $this->lastValueType = 'i64';
            return $out;
        }
        $table = ($prop === 'value') ? '__values' : '__names';
        $gep = $this->ssa->allocReg();
        $out .= '  ' . $gep . ' = getelementptr inbounds [' . $n . ' x ptr], ptr @'
              . $this->mangle($ecls) . $table . ', i64 0, i64 ' . $ord . "\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load ptr, ptr ' . $gep . "\n";
        $b = $this->ssa->allocReg();
        $out .= '  ' . $b . ' = call i64 @__manticore_box_ptr(ptr ' . $r . ")\n";
        $this->lastValue = $b; $this->lastValueType = 'i64';
        return $out;
    }

    /** `$enumCase->name` / `->value` via the global tables. */
    private function emitEnumProp(PropertyAccess_ $pa, string $ecls): string
    {
        $ed = $this->enums[$ecls];
        $n = \count($ed->caseNames);
        $out = $this->emitNode($pa->object);
        $out .= $this->coerceToI64();
        $ord = $this->lastValue;
        // A nullable-enum CELL receiver (`Enum::tryFrom(...)->name`) carries
        // box_object(singleton), not a raw ordinal — mask to the data ptr and
        // load the ordinal at +16 (mirrors emitEnumCellSingletons' layout).
        if ($pa->object->type->kind === Type::KIND_CELL) {
            $m = $this->ssa->allocReg();
            $out .= '  ' . $m . ' = and i64 ' . $ord . ", 281474976710655\n";
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = inttoptr i64 ' . $m . " to ptr\n";
            $g0 = $this->ssa->allocReg();
            $out .= '  ' . $g0 . ' = getelementptr i8, ptr ' . $p . ", i64 16\n";
            $ordR = $this->ssa->allocReg();
            $out .= '  ' . $ordR . ' = load i64, ptr ' . $g0 . "\n";
            $ord = $ordR;
        }
        // The enum tables are emitted under the mangled FQN (EmitLlvmModule);
        // the key lookup above uses the raw name, the symbol must match emit.
        $eclsSym = $this->mangle($ecls);
        if ($pa->property === 'value' && $this->edBacking($ed) === 'int') {
            $gep = $this->ssa->allocReg();
            $out .= '  ' . $gep . ' = getelementptr inbounds [' . (string)$n . ' x i64], ptr @'
                  . $this->mangle($ecls) . '__values, i64 0, i64 ' . $ord . "\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = load i64, ptr ' . $gep . "\n";
            $this->lastValue = $r; $this->lastValueType = 'i64';
            return $out;
        }
        // 'name', or string-backed 'value' → a ptr array.
        $table = ($pa->property === 'value') ? '__values' : '__names';
        $gep = $this->ssa->allocReg();
        $out .= '  ' . $gep . ' = getelementptr inbounds [' . (string)$n . ' x ptr], ptr @'
              . $this->mangle($ecls) . $table . ', i64 0, i64 ' . $ord . "\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load ptr, ptr ' . $gep . "\n";
        $this->lastValue = $r; $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * Emit a magic-method call `$obj-><method>($name[, $value])` for property /
     * method overloading (__get/__set/__isset/__unset). The property name rides
     * as an interned string ptr; lastValue ← the i64 result (a void method like
     * __set returns a dummy 0). All user methods emit as `define i64`.
     */
    private function emitMagicCall(string $methodCls, string $method, string $objPtrReg, string $propName,
                                   ?string $valArg, string $nameI64 = ''): string
    {
        $oi = $this->ssa->allocReg();
        $out = '  ' . $oi . ' = ptrtoint ptr ' . $objPtrReg . " to i64\n";
        $si = $nameI64;
        if ($si === '') {
            $kid = $this->pool->intern($propName);
            $si = $this->ssa->allocReg();
            $out .= '  ' . $si . ' = ptrtoint ptr ' . $this->strLitId($kid) . " to i64\n";
        }
        $args = 'i64 ' . $oi . ', i64 ' . $si;
        if ($valArg !== null) { $args .= ', i64 ' . $valArg; }
        $target = $methodCls . '__' . $method;
        if (!$this->hasEmittedFunction($target)) {
            $this->lastValue = '0';
            $this->lastValueType = 'i64';
            $thr = new \Compile\Mir\Call(
                '__mir_throw_error',
                [new \Compile\Mir\StringConst(
                    'Call to undefined method ' . $methodCls . '::' . $method . '()',
                    Type::string_())],
                Type::cell(),
            );
            return $out . $this->emitNode($thr);
        }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @manticore_' . $this->mangle($methodCls)
              . '__' . $method . '(' . $args . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        // Trusted by signature, as every call is.
        $mrt = $this->sigs->returnType[$methodCls . '__' . $method] ?? null;
        if ($mrt !== null && $mrt->kind === Type::KIND_CELL) { $this->markCellOpaque($r); }
        return $out;
    }

    /** From this many overloading classes a helper's magic arms share one dispatcher. */
    private const MAGIC_SHARED_MIN = 3;

    /**
     * Call the module's shared `__get`/`__set` dispatcher for `$prop` on `$obj`;
     * lastValue ← its i64 (a cell for `__get`).
     *
     * Every per-property reader and writer carried one arm per class that
     * overloads the method, and those arms differ only in the property NAME:
     * php-cs-fixer's ~1 100 writers each had DOMNode's ten subclasses and
     * SimpleXMLElement, 11k `__set` calls in all. The helper now sends every
     * such class_id to one block, and the class switch lives once, here.
     */
    private function magicDispatchCall(string $method, string $obj, string $prop, string $val): string
    {
        $sym = $this->magicDispatchFn($method);
        $kid = $this->pool->intern($prop);
        $r = $this->ssa->allocReg();
        $out = '  ' . $r . ' = call i64 ' . $sym . '(ptr ' . $obj . ', ptr '
             . $this->strLitId($kid) . ', i64 ' . $val . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        if ($method === '__get') { $this->markCellOpaque($r); }
        return $out;
    }

    /** `__set($name, $value)` through the shared dispatcher with a RUNTIME name pointer (`$o->$n = v` on an undeclared name). */
    private function emitDynMagicSet(string $objPtr, string $keyP, string $val): string
    {
        $sym = $this->magicDispatchFn('__set');
        $r = $this->ssa->allocReg();
        return '  ' . $r . ' = call i64 ' . $sym . '(ptr ' . $objPtr . ', ptr ' . $keyP . ', i64 ' . $val . ")\n";
    }

    /** `i64 (ptr obj, ptr name, i64 val)` switching on class_id over every class
     *  that overloads `$method` — the arm set of {@see magicPropHolders} for a
     *  name no class declares. Built once per module. */
    private function magicDispatchFn(string $method): string
    {
        $key = '__mc_magic_' . $method;
        $sym = '@' . $this->mirHelperSym($key);
        if (isset($this->propertyReadHelpers[$key])) { return $sym; }
        $this->propertyReadHelpers[$key] = '';

        $oldSsa = $this->ssa;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $oldCellProv = $this->cellProv;
        $oldCellSinkOrd = $this->cellSinkOrd;
        $oldCellSinkFn = $this->cellSinkFnOverride;
        $this->ssa = new SsaBuilder();
        $this->ssa->reset();
        $this->resetCellGuardFrame();
        $this->cellSinkFnOverride = \ltrim($sym, '@');
        // linkonce_odr, not internal: every property helper calls it, and a split
        // module copies an internal body together with EVERY internal body that
        // names it — all ~2 200 helpers into each part. The module token in the
        // symbol keeps two modules' different bodies from coalescing.
        $out = 'define linkonce_odr i64 ' . $sym . "(ptr %obj, ptr %name, i64 %val) {\nentry:\n";
        $ni = $this->ssa->allocReg();
        $out .= '  ' . $ni . " = ptrtoint ptr %name to i64\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $this->rt->needsTagged = true;
        $null = $this->ssa->allocReg();
        $out .= '  ' . $null . " = call i64 @__manticore_box_null()\n";
        $out .= '  store i64 ' . $null . ', ptr ' . $res . "\n";
        $out .= $this->emitLoadClassId('%obj');
        $cid = $this->classIdReg;
        $end = $this->ssa->allocLabel('md.end');
        $switch = '  switch i64 ' . $cid . ', label %' . $end . " [\n";
        $bodies = '';
        foreach ($this->methodHolders($method) as $cn => $decl) {
            $cd = $this->classes[$cn];
            if ($cd->isStruct || $cd->usesBag()) { continue; }
            if ($this->isClosureClass($cn) || $this->isEnumClass($cn)) { continue; }
            $lbl = $this->ssa->allocLabel('md.case');
            $switch .= '    i64 ' . (string)$cd->classId . ', label %' . $lbl . "\n";
            $bodies .= $lbl . ":\n";
            $bodies .= $method === '__get'
                ? $this->emitMagicGetCell($decl, '%obj', '', null, $ni)
                : $this->emitMagicCall($decl, $method, '%obj', '', '%val', $ni);
            $bodies .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $bodies .= '  br label %' . $end . "\n";
        }
        $out .= $switch . "  ]\n" . $bodies . $end . ":\n";
        $ret = $this->ssa->allocReg();
        $out .= '  ' . $ret . ' = load i64, ptr ' . $res . "\n  ret i64 " . $ret . "\n}\n\n";
        $this->propertyReadHelpers[$key] = $out;

        $this->ssa = $oldSsa;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;
        return $sym;
    }

    /**
     * In a helper's default arm: branch to `$magicLbl` when the class `$cid` is one
     * {@see magicDispatchFn} answers for, else fall through to what follows.
     */
    private function magicHolderBranch(string $method, string $cid, string $magicLbl): string
    {
        $key = '__mc_magic_has_' . $method;
        $sym = '@' . $this->mirHelperSym($key);
        if (!isset($this->propertyReadHelpers[$key])) {
            // linkonce_odr for the reason magicDispatchFn gives.
            $out = 'define linkonce_odr i1 ' . $sym . "(i64 %cid) {\nentry:\n  switch i64 %cid, label %no [\n";
            foreach ($this->methodHolders($method) as $cn => $_decl) {
                $cd = $this->classes[$cn];
                if ($cd->isStruct || $cd->usesBag()) { continue; }
                if ($this->isClosureClass($cn) || $this->isEnumClass($cn)) { continue; }
                $out .= '    i64 ' . (string)$cd->classId . ", label %yes\n";
            }
            $out .= "  ]\nyes:\n  ret i1 true\nno:\n  ret i1 false\n}\n\n";
            $this->propertyReadHelpers[$key] = $out;
        }
        $h = $this->ssa->allocReg();
        $cont = $this->ssa->allocLabel('magic.no');
        return '  ' . $h . ' = call i1 ' . $sym . '(i64 ' . $cid . ")\n"
            . '  br i1 ' . $h . ', label %' . $magicLbl . ', label %' . $cont . "\n" . $cont . ":\n";
    }

    private function hasEmittedFunction(string $name): bool
    {
        return isset($this->definedFns[$this->mangle($name)])
            || isset($this->definedFns[$name]);
    }

    /** Classes implementing `$iface` that actually resolve `$method` — the arm
     *  set for {@see emitErasedIfaceCall}. @return array<string,string> class => declarer */
    private function ifaceMethodHolders(string $iface, string $method): array
    {
        $holders = [];
        foreach ($this->methodHolders($method) as $cn => $decl) {
            $cd = $this->classes[$cn];
            if ($cd->isStruct || $this->isClosureClass($cn) || $this->isEnumClass($cn)) {
                continue;
            }
            if (!$this->classImplements($cn, $iface)) { continue; }
            $holders[$cn] = $decl;
        }
        return $holders;
    }

    /**
     * Call `$method` on an ERASED receiver — a raw object pointer whose class is
     * only known at runtime — by dispatching on its class_id across every class
     * implementing `$iface`. `$argRegs` are already-emitted i64 args (cells for a
     * `mixed` parameter). lastValue ← the i64 result; an unmatched class_id
     * yields 0.
     *
     * `ArrayAccess` and `Countable` were dispatched ONLY from a statically known
     * class, so the moment the receiver erased — and `simplexml_load_string`'s
     * `SimpleXMLElement|false` erases to a cell immediately — `$sxe['id']` fell
     * through to `__mir_array_get_str` on an OBJECT pointer and `count($sxe->x)`
     * loaded the object header as a vec length. Same shape as the `__get` arms
     * in {@see emitRawPropByClassId}: one arm per class, the declarer resolved
     * per class so an override still wins.
     * @param string[] $argRegs
     */
    private function emitErasedIfaceCall(string $objPtr, string $iface, string $method,
                                         array $argRegs): string
    {
        // ONE copy per module, CALLED — not spliced into every site. The arm set
        // is a pure function of (iface, method) and THIS module's class table;
        // nothing about the call site enters it except the receiver and the
        // arguments, which are the parameters. Splicing it inline cost the
        // symfony-demo T5 build 2.5 GB of IR: `Symfony\Flex\Flex::activate`
        // alone reached 428 MB — 3.2 MB per line of its 134-line body — with
        // 2828 of these switches in that one function, each carrying an arm per
        // class in a ~2800-class module. It is the same mistake, and the same
        // fix, as the class-table walk ({@see EmitLlvmBuiltins::emitObjectVarsFn}).
        $key = $iface . '|' . $method . '|' . (string)\count($argRegs);
        $this->erasedIfaceIface[$key] = $iface;
        $this->erasedIfaceMethod[$key] = $method;
        $this->erasedIfaceArgc[$key] = \count($argRegs);
        $oi = $this->ssa->allocReg();
        $out = '  ' . $oi . ' = ptrtoint ptr ' . $objPtr . " to i64\n";
        $args = 'i64 ' . $oi;
        foreach ($argRegs as $ar) { $args .= ', i64 ' . $ar; }
        $rr = $this->ssa->allocReg();
        $out .= '  ' . $rr . ' = call i64 @' . $this->erasedIfaceSym($iface, $method, \count($argRegs))
              . '(' . $args . ")\n";
        $this->lastValue = $rr;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** The out-of-line symbol for one erased-interface dispatcher. */
    private function erasedIfaceSym(string $iface, string $method, int $argc): string
    {
        $i = \Compile\SymbolName::ident($iface);
        return $this->mirHelperSym('__mir_eicall_' . $i . '__' . $method . '_' . (string)$argc);
    }

    /**
     * The bodies for every erased-interface dispatcher a site asked for, emitted
     * beside the function bodies (not the preamble — the arm set is
     * module-local, so this must never be a `linkonce_odr` symbol that could
     * coalesce with another module's table).
     *
     * `optnone` for the same reason the object-vars walk carries it: this is the
     * SLOW path by construction — the receiver's class is unknown — and a
     * 2800-arm linear dispatcher is the single most expensive thing to hand an
     * optimizer for no runtime gain.
     */
    private function emitErasedIfaceFns(): string
    {
        $out = '';
        foreach ($this->erasedIfaceIface as $key => $iface) {
            $this->ssa->reset();
            $method = $this->erasedIfaceMethod[$key] ?? '';
            $argc = $this->erasedIfaceArgc[$key] ?? 0;
            if ($method === '') { continue; }
            $holders = $this->ifaceMethodHolders($iface, $method);
            $params = 'i64 %o';
            for ($i = 0; $i < $argc; $i++) { $params .= ', i64 %a' . (string)$i; }
            $body = "  %op = inttoptr i64 %o to ptr\n";
            $res = $this->ssa->allocReg();
            $body .= '  ' . $res . " = alloca i64\n";
            $end = $this->ssa->allocLabel('ei.end');
            $def = $this->ssa->allocLabel('ei.default');
            $body .= $this->emitLoadClassId('%op');
            /** @var string[] $switchChunks */
            $switchChunks = ['  switch i64 ' . $this->classIdReg . ', label %' . $def . " [\n"];
            /** @var string[] $bodyChunks */
            $bodyChunks = [];
            foreach ($holders as $cname => $declCls) {
                $lbl = $this->ssa->allocLabel('ei.case');
                $switchChunks[] = '    i64 ' . (string)$this->classes[$cname]->classId
                    . ', label %' . $lbl . "\n";
                $bodyChunks[] = $lbl . ":\n";
                $args = 'i64 %o';
                // The arguments arrive as cells (the interface says `mixed`), but
                // an implementor may declare — or document — a concrete type for
                // the slot: Laravel's `Container::offsetExists($offset)` is
                // `@param string`, so its body reads the key as a raw string and
                // a boxed one faulted in the array lookup. Decode each cell to the
                // callee's own parameter type, as a direct call does.
                $ptypes = $this->sigs->paramTypes[$declCls . '__' . $method] ?? [];
                for ($i = 0; $i < $argc; $i++) {
                    $pt = $ptypes[$i + 1] ?? null;
                    if ($pt === null || $pt->kind === Type::KIND_CELL || $pt->kind === Type::KIND_UNKNOWN) {
                        $args .= ', i64 %a' . (string)$i;
                        continue;
                    }
                    $this->lastValue = '%a' . (string)$i;
                    $this->lastValueType = 'i64';
                    $bodyChunks[] = $this->unboxCellToType($pt);
                    $bodyChunks[] = $this->coerceToI64();
                    $args .= ', i64 ' . $this->lastValue;
                }
                $r = $this->ssa->allocReg();
                $bodyChunks[] = '  ' . $r . ' = call i64 @manticore_' . $this->mangle($declCls)
                               . '__' . $method . '(' . $args . ")\n";
                $bodyChunks[] = '  store i64 ' . $r . ', ptr ' . $res . "\n";
                $bodyChunks[] = '  br label %' . $end . "\n";
            }
            $switchChunks[] = "  ]\n";
            $body .= \implode('', $switchChunks) . \implode('', $bodyChunks);
            unset($switchChunks, $bodyChunks);
            $body .= $def . ":\n";
            $body .= '  store i64 0, ptr ' . $res . "\n";
            $body .= '  br label %' . $end . "\n";
            $body .= $end . ":\n";
            $rr = $this->ssa->allocReg();
            $body .= '  ' . $rr . ' = load i64, ptr ' . $res . "\n";
            $out .= 'define linkonce_odr i64 @' . $this->erasedIfaceSym($iface, $method, $argc)
                  . '(' . $params . ") noinline optnone {\nentry:\n" . $body
                  . '  ret i64 ' . $rr . "\n}\n\n";
        }
        return $out;
    }

    /**
     * `__get` on an ERASED receiver, boxed to a tagged cell by the method's
     * DECLARED return type. lastValue ← the cell.
     *
     * The class_id switches around it hand every other arm through
     * {@see emitFixedPropLoad}, whose contract is a self-describing cell; the
     * magic arm used to store `emitMagicCall`'s RAW i64 beside them. A `__get`
     * returning an object therefore put a bare pointer into a cell channel, and
     * the consumer read it untagged: `(string)$sxe->title` rendered the pointer
     * as a denormal double (2.15E-314) because the cell→string dispatch saw no
     * NaN-box and fell to the float arm.
     */
    /**
     * `$obj->undeclared` through `__get`, boxed for a CELL consumer.
     *
     * The box is the consumer's, not the getter's: `__get(): mixed` already
     * hands back a cell and `boxRawValue` passes it through, but a getter with a
     * CONCRETE return (`__get(): string`) yields a raw pointer, and inference
     * types the access with that same concrete type — so boxing it
     * unconditionally handed `echo` a NaN-boxed word to dereference (`Echoer`
     * in magic_get_set: a tag-4 address, SIGSEGV). `$want` is the access node's
     * own type; a concrete one wants the raw value and gets it.
     */
    private function emitMagicGetCell(string $declCls, string $objPtrReg, string $prop, ?Type $want = null,
                                      string $nameI64 = ''): string
    {
        $out = $this->emitMagicCall($declCls, '__get', $objPtrReg, $prop, null, $nameI64);
        if ($want !== null && $want->kind !== Type::KIND_CELL && $want->kind !== Type::KIND_UNKNOWN) {
            return $out;
        }
        return $out . $this->boxRawValue($this->lastValue,
            $this->sigs->returnType[$declCls . '____get'] ?? null);
    }

    /** The class the function being emitted was written in: '' for global code,
     *  null where its scope is not knowable (a closure — rebindable — a runtime
     *  thunk or built-in code), where no access is checked. */
    private function accessScope(): ?string
    {
        $f = $this->frame;
        if ($f->isMain) { return ''; }
        if ($f->isClosure && !$f->isPrelude && isset($this->unscopedClosures[$f->name])) { return ''; }
        if ($f->isPrelude || $f->isClosure || $f->isTrampoline) { return null; }
        $nm = $f->name;
        if (\strncmp($nm, '__', 2) === 0) { return null; }
        $best = '';
        $i = \strpos($nm, '__', 1);
        while ($i !== false) {
            $c = \substr($nm, 0, $i);
            if (isset($this->classes[$c])) { $best = $c; }
            $i = \strpos($nm, '__', $i + 1);
        }
        return $best;
    }

    /** A reified specialization (`Box$of$int`) answers for its origin. */
    private function accessCanon(string $cls): string
    {
        $cd = $this->classes[$cls] ?? null;
        return $cd !== null && $cd->originClass !== '' ? $cd->originClass : $cls;
    }

    private function accessIsA(string $c, string $anc): bool
    {
        for ($d = 0; $c !== '' && $d < 64; $d = $d + 1) {
            if ($c === $anc) { return true; }
            $cd = $this->classes[$c] ?? null;
            if ($cd === null) { return false; }
            $c = $cd->parent;
        }
        return false;
    }

    /** Whether code in the current scope may NOT touch a `$vis` member declared in `$owner`. */
    private function accessDenied(string $vis, string $owner): bool
    {
        if ($vis === 'public' || $vis === '' || $owner === '') { return false; }
        $s = $this->accessScope();
        if ($s === null) { return false; }
        if ($vis === 'private') { return $this->accessCanon($s) !== $this->accessCanon($owner); }
        return $s === '' || !($this->accessIsA($s, $owner) || $this->accessIsA($owner, $s));
    }

    private function accessScopeLabel(): string
    {
        $s = $this->accessScope();
        return $s === null || $s === '' ? 'global scope' : 'scope ' . $s;
    }

    /** php's message for `$obj->prop` on a `$cls` receiver that the current scope may not reach, '' when allowed. */
    private function propAccessError(string $cls, string $prop): string
    {
        $cd = $this->classes[$cls] ?? null;
        $pm = $cd === null ? null : ($cd->propertyMeta[$prop] ?? null);
        if ($pm === null || $pm->isStatic || $pm->visibility === 'public') { return ''; }
        // An ancestor's private property is invisible to the subclass, not forbidden:
        // php treats the name as a dynamic one there.
        if ($pm->visibility === 'private' && $this->accessCanon($pm->declaringClass) !== $this->accessCanon($cls)) { return ''; }
        if (!$this->accessDenied($pm->visibility, $pm->declaringClass)) { return ''; }
        return 'Cannot access ' . $pm->visibility . ' property ' . $cls . '::$' . $prop;
    }

    /** php's message for `$obj->m()` on a `$cls` receiver that the current scope may not reach, '' when allowed. */
    private function methodAccessError(string $cls, string $method): string
    {
        $cd = $this->classes[$cls] ?? null;
        $mm = $cd === null ? null : ($cd->methodMeta[$method] ?? null);
        if ($mm === null || !$this->accessDenied($mm->visibility, $mm->declaringClass)) { return ''; }
        return 'Call to ' . $mm->visibility . ' method ' . $mm->declaringClass . '::' . $method
            . '() from ' . $this->accessScopeLabel();
    }

    /** `$recv` evaluated for its effects, then a throw of `$msg` — and the real access follows
     *  in code that never runs, so the node still types and emits as it always did. */
    private function emitAccessDenied(Node $recv, string $msg): string
    {
        $out = $recv->kind === Node::KIND_LOAD_LOCAL ? '' : $this->emitNode($recv);
        return $out . $this->emitThrowIf('true', 'Error', $msg);
    }

    /** The class in `$cls`'s ancestry that DECLARES `$prop` as `readonly`, or ''
     *  — only that class's scope may write the slot. */
    private function readonlyDeclClass(string $cls, string $prop): string
    {
        $c = $cls;
        while ($c !== '' && isset($this->classes[$c])) {
            if ($this->classes[$c]->propertyReadonly[$prop] ?? false) { return $c; }
            $c = $this->classes[$c]->parent;
        }
        return '';
    }

    /** Whether `$cls` or an ancestor is declared `readonly class`. */
    private function isReadonlyClassChain(string $cls): bool
    {
        $c = $cls;
        while ($c !== '' && isset($this->classes[$c])) {
            if ($this->classes[$c]->isReadonlyClass) { return true; }
            $c = $this->classes[$c]->parent;
        }
        return false;
    }

    /** `throw new Error($msg)` in place. */
    private function emitThrowError(string $msg): string
    {
        return $this->emitNode(new \Compile\Mir\Throw_(
            new \Compile\Mir\NewObj('Error', [
                new \Compile\Mir\StringConst($msg, Type::string_()),
                new \Compile\Mir\IntConst(0, Type::int_()),
                new \Compile\Mir\NullConst(Type::obj('Throwable')),
            ], Type::obj('Error')),
            Type::void(),
        ));
    }

    /**
     * A `readonly` property is initialised ONCE: a store to a slot whose init bit is already set is
     * php's `Error`. `__clone` is exempt (php 8.3 lets it re-initialise).
     */
    private function emitReadonlyReinitGuard(\Compile\Mir\StoreProperty $n, string $objPtr, string $gep): string
    {
        $cls = $n->object->type->class ?? '';
        if ($cls === '' || $this->readonlyDeclClass($cls, $n->property) === '') { return ''; }
        if (\str_ends_with($this->frame->name, '__clone') || \str_starts_with($this->frame->name, '__mc_unser_set')) { return ''; }
        $out = '';
        $set = $this->emitInitTest($objPtr, $this->initMapHolder($n->object, $n->property), $n->property,
            $this->propertyOffsetOrNull($n->object, $n->property) ?? -1, $gep, $out);
        if ($set === '') { return ''; }
        $keep = $this->lastValue;
        $keepT = $this->lastValueType;
        $out .= $this->emitThrowIf($set, 'Error', 'Cannot modify readonly property ' . $this->readonlyDeclClass($cls, $n->property) . '::$' . $n->property);
        $this->lastValue = $keep;
        $this->lastValueType = $keepT;
        return $out;
    }

    private function emitStoreProperty(\Compile\Mir\StoreProperty $n): string
    {
        $acls = $n->object->type->kind === Type::KIND_OBJ ? ($n->object->type->class ?? '') : '';
        if ($acls !== '' && isset($this->enums[$acls]) && ($n->property === 'name' || $n->property === 'value')) {
            return $this->emitNode($n->value)
                . $this->emitThrowError('Cannot modify readonly property ' . $acls . '::$' . $n->property);
        }
        $aerr = $acls !== '' ? $this->propAccessError($acls, $n->property) : '';
        if ($aerr === '') { return $this->emitStorePropertyAllowed($n); }
        $setCls = $this->resolveMethodClass($acls, '__set');
        if ($setCls !== '') {
            $out = $this->emitNode($n->object);
            $out .= $this->coerceToPtr();
            $objPtr = $this->lastValue;
            $out .= $this->emitNode($n->value);
            $out .= $this->boxToCell($n->value->type, $n->value);
            $val = $this->lastValue;
            $out .= $this->emitMagicCall($setCls, '__set', $objPtr, $n->property, $val);
            $this->lastValue = $val;
            $this->lastValueType = 'i64';
            return $out;
        }
        return $this->emitAccessDenied($n->object, $aerr) . $this->emitStorePropertyAllowed($n);
    }

    private function emitStorePropertyAllowed(\Compile\Mir\StoreProperty $n): string
    {
        // A DYNAMIC property of a bag class takes the REF cell as its value: the
        // bag store binds it ({@see UnifiedArrayRuntime::emitBagSetStr}).
        $rcls = $n->object->type->class ?? '';
        $bagRef = $n->value->kind === Node::KIND_REF_CELL && $rcls !== '' && isset($this->classes[$rcls])
            && $n->object->type->kind === Type::KIND_OBJ
            && $this->classes[$rcls]->usesBag() && $this->classes[$rcls]->propertyOffset($n->property) < 0
            && !isset($this->classes[$rcls]->propHooks[$n->property]);
        if ($n->value->kind === Node::KIND_REF_CELL && !$bagRef) {
            return $this->emitRebindProperty($n);
        }
        // A UNION receiver has no single layout: dispatch the store on the runtime
        // class_id to each atom's slot offset (mirrors emitUnionPropertyAccess).
        if ($n->object->type->kind === Type::KIND_UNION) {
            return $this->emitUnionStoreProperty($n);
        }
        // A classless receiver (an erased `mixed` / `object` value with no static
        // class) has no static slot offset: recover the runtime class from the
        // object header and store its REAL slot. The old fall-through blind-wrote
        // slot 16 as a bag pointer → a wild write / SIGSEGV. Gate on "not a KNOWN
        // class" via isset (NOT `class === ''`): a null class field reads back as
        // garbage under the native self-build, so `=== ''` is false there while
        // `isset($this->classes[garbage])` is reliably false.
        $scls = $n->object->type->class ?? '';
        if (!($scls !== '' && isset($this->classes[$scls]))
            && ($n->object->type->kind === Type::KIND_CELL
                || $n->object->type->kind === Type::KIND_UNKNOWN
                || $n->object->type->kind === Type::KIND_OBJ)) {
            return $this->emitCellStoreProperty($n);
        }
        // A write to a `readonly` property from OUTSIDE its declaring class scope
        // is a fatal Error (PHP throws a catchable `Error`). Types are resolved
        // by now, so if the receiver's class chain declares this property
        // `readonly` in a class the CURRENT function (`Class__method`) is not part
        // of, evaluate the RHS (side effects) then throw in place of the store.
        // A write inside the class (constructor init) proceeds; single-init is not
        // enforced (that needs flow analysis).
        $roCls = $n->object->type->class ?? '';
        if ($roCls !== '') {
            $roDecl = $this->readonlyDeclClass($roCls, $n->property);
            // The generated unserialize filler is exempt: php's unserialize
            // INITIALISES a readonly property on a freshly-created object, and
            // the filler runs in declaring scope by construction (it is written
            // from the class table, one arm per class, and reached only from
            // `unserialize`). The guard is a frame-NAME prefix test, not a scope
            // model, so the exemption has to be spelled out here.
            // A closure whose scope is unknown here (bound at run time by Closure::bind) is let through, as
            // accessDenied does; a closure written at top level has the global scope and is not.
            $roScopeOk = $this->frame->isClosure && !$this->frame->isPrelude && $this->accessScope() === null;
            if ($roDecl !== '' && !$roScopeOk && !\str_starts_with($this->frame->name, $roDecl . '__')
                && !\str_starts_with($this->frame->name, '__mc_unser_set')
                && !\str_starts_with($this->frame->name, '__mc_pset_')) {
                $out = $this->emitNode($n->value);
                $msg = 'Cannot modify readonly property ' . $roDecl . '::$' . $n->property;
                // Supply every ctor arg — emitNewObj does NOT pad defaults (that
                // happens at AST→MIR); a short arg list leaves `code`/`previous`
                // as garbage registers and the ctor retains a bogus `previous`.
                $throw = new \Compile\Mir\Throw_(
                    new \Compile\Mir\NewObj('Error', [
                        new \Compile\Mir\StringConst($msg, Type::string_()),
                        new \Compile\Mir\IntConst(0, Type::int_()),
                        new \Compile\Mir\NullConst(Type::obj('Throwable')),
                    ], Type::obj('Error')),
                    Type::void(),
                );
                return $out . $this->emitNode($throw);
            }
        }
        // `readonly class`: a property that is not declared cannot be created.
        if ($roCls !== '' && $this->isReadonlyClassChain($roCls)
            && $this->classes[$roCls]->propertyOffset($n->property) === -1
            && $this->resolveMethodClass($roCls, '__set') === '') {
            return $this->emitNode($n->value)
                . $this->emitThrowError('Cannot create dynamic property ' . $roCls . '::$' . $n->property);
        }
        // PHP 8.4 property hook: a set hook replaces the write (unless bypassed —
        // default init — or we are inside this property's own hook).
        $hcls = $n->object->type->class ?? '';
        if (!$n->bypassHook && $hcls !== '' && isset($this->classes[$hcls])
            && isset($this->classes[$hcls]->propHooks[$n->property])) {
            $hk = $this->classes[$hcls]->propHooks[$n->property];
            if ($hk['set'] !== '' && !$this->insideOwnHook($hk)) {
                return $this->emitHookSet($n->object, $hk['set'], $n->value, $n->property);
            }
        }
        // Dynamic property on a bag class → set the boxed value in the
        // property-bag assoc, threading any realloc back to the slot.
        $bcls = $n->object->type->class ?? '';
        if ($bcls !== '' && isset($this->classes[$bcls])
            && $this->classes[$bcls]->usesBag()
            && $this->classes[$bcls]->propertyOffset($n->property) === -1) {
            $bcd = $this->classes[$bcls];
            $out = $this->emitNode($n->object);
            $out .= $this->coerceToPtr();
            $objPtr = $this->lastValue;
            $bg = $this->ssa->allocReg();
            $out .= '  ' . $bg . ' = getelementptr inbounds i8, ptr ' . $objPtr
                  . ', i64 ' . (string)$bcd->bagOffset() . "\n";
            $bagI = $this->ssa->allocReg();
            $out .= '  ' . $bagI . ' = load i64, ptr ' . $bg . "\n";
            $bagP = $this->ssa->allocReg();
            $out .= '  ' . $bagP . ' = inttoptr i64 ' . $bagI . " to ptr\n";
            $out .= $this->emitBagStoreValue($n->value);
            $val = $this->lastValue;
            $kid = $this->pool->intern($n->property);
            $nb = $this->ssa->allocReg();
                        $out .= '  ' . $nb . ' = call ptr @__mir_bag_set_str(ptr ' . $bagP
                  . ', ptr ' . $this->strLitId($kid) . ', i64 ' . $val . ")\n";
        $out .= $this->emitReprStamp($nb, \Compile\MemoryAbi::ARRAY_REPR_CELL);
            $nbI = $this->ssa->allocReg();
            $out .= '  ' . $nbI . ' = ptrtoint ptr ' . $nb . " to i64\n";
            $out .= '  store i64 ' . $nbI . ', ptr ' . $bg . "\n";
            $this->lastValue = $val;
            $this->lastValueType = 'i64';
            return $out;
        }
        // Property overloading: writing an undeclared property on a class that
        // defines __set routes through `$obj->__set('name', $value)`.
        $scls = $n->object->type->class ?? '';
        if ($scls !== '' && isset($this->classes[$scls])
            && $this->classes[$scls]->propertyOffset($n->property) === -1) {
            $setCls = $this->resolveMethodClass($scls, '__set');
            if ($setCls !== '') {
                $out = $this->emitNode($n->object);
                $out .= $this->coerceToPtr();
                $objPtr = $this->lastValue;
                $out .= $this->emitNode($n->value);
                $out .= $this->boxToCell($n->value->type, $n->value);
                $val = $this->lastValue;
                $out .= $this->emitMagicCall($setCls, '__set', $objPtr, $n->property, $val);
                $this->lastValue = $val;
                $this->lastValueType = 'i64';
                return $out;
            }
        }
        // The class is KNOWN but puts `$prop` nowhere: a static offset would be
        // the slot-16 default, i.e. a blind write into the first field of
        // whatever object actually arrives. The class_id dispatch above is the
        // honest answer, and it is the same one the classless receiver takes.
        // Mirrors the READ side in {@see emitPropertyAccess}; a closure rebound
        // by `Closure::bind` to a foreign scope is what makes this reachable.
        if (!$this->propHasTypedSlot($n->object, $n->property)) {
            return $this->emitCellStoreProperty($n);
        }
        // Amortized `$this->s .= …` — the property analogue of the local
        // self-append in {@see EmitLlvmLocals::emitStoreLocal}, and worth as much:
        // without it a string accumulated into a property is a fresh O(n) concat
        // per append, i.e. QUADRATIC. Measured on 40k×64B appends: 9215 ms here
        // against php's 2380 ms, while the same loop over a LOCAL was 0 ms. Every
        // class that builds a string — serializer, template, response body,
        // ByteBuffer — sits on this shape.
        $self = $this->selfAppendProperty($n);
        if ($self !== null) {
            return $self;
        }
        $out = $this->emitNode($n->object);
        $out .= $this->coerceToPtr();
        $objPtr = $this->lastValue;
        // The object now owns a second reference to a vec / obj value.
        // When the stored value's own type is erased (a bare-`array`
        // param lowers to unknown), fall back to the property's declared
        // type so a vec/assoc/obj property still co-owns the buffer —
        // otherwise the source local's scope-exit release frees it.
        $pcls = $n->object->type->class ?? '';
        $propType = ($pcls !== '' && isset($this->classes[$pcls]))
            ? ($this->classes[$pcls]->propertyTypes[$n->property] ?? null)
            : null;
        // An INT stored into a `float` slot converts (php coerces on assignment); the raw
        // store left the integer's bits to be read back as a double.
        if ($propType !== null && $propType->kind === Type::KIND_FLOAT && $n->value->type->kind === Type::KIND_INT) {
            $n->value = new \Compile\Mir\Cast('float', $n->value, Type::float_());
        }
        $out .= $this->emitNode($n->value);
        // A self-describing cell property (scalar-nullable OR a `mixed` prop
        // whose every store boxes in place) NaN-boxes the value so the slot is
        // tag-dispatchable (var_dump / `=== null`, null distinct from 0). An
        // rc-managed payload (string/object) is retained on the RAW pointer
        // BEFORE boxing — a tagged cell would mis-locate the rc header. A cell
        // -array backing slot keeps the raw store + rc co-own.
        // An assignment is an EXPRESSION, and its value is the value ASSIGNED —
        // not the slot's storage encoding. `$res` therefore tracks the value in
        // the repr `$n->type` promises (the RHS type), while `$val` is what the
        // slot receives. They diverge exactly when the slot boxes: returning the
        // boxed word left `$v = ($o->mixedProp = 'x')` handing a NaN-tagged
        // pointer to a consumer typed `string`, which inttoptr'd and dereferenced
        // it. Same invariant emitStoreLocal keeps.
        if ($this->cellPropBoxed($propType, $pcls, $n->property)) {
            $vk = $n->value->type->kind;
            if ($vk === Type::KIND_CELL) {
                // Already a boxed cell — store as-is (repr already agrees). The
                // slot owns it ({@see EmitLlvmRuntime}'s class drop releases a
                // cell slot), so a borrowed one takes its count by tag.
                $out .= $this->coerceToI64();
                $val = $this->lastValue;
                $out .= $this->retainCellPayload($n->value);
                $this->lastValue = $val;
                $this->lastValueType = 'i64';
                $res = $val;
                $resTy = 'i64';
            } elseif ($vk === Type::KIND_ARRAY && $n->value->type->element !== null
                && $this->isEnumType($n->value->type->element)) {
                // An enum ELEMENT is an ordinal and has no element hint, so a
                // flat box leaves an erased reader a tag-0 word (`float(0)`).
                // The rebuild resolves each ordinal to its singleton and the
                // slot owns the fresh cell array.
                $out .= $this->coerceToI64();
                $raw = $this->lastValue;
                $out .= $this->boxToCell($n->value->type, $n->value);
                $val = $this->lastValue;
                $res = $raw;
                $resTy = 'i64';
            } elseif ($vk === Type::KIND_ARRAY) {
                // An array is boxed FLAT — the same buffer under a tag, its
                // element hint intact, never the cell rebuild — exactly as a
                // static-prop / $GLOBALS slot holds one ({@see boxForViewSlot}):
                // every element consumer of a cell base decodes by the hint. The
                // slot co-owns the buffer, so retain the RAW pointer first.
                $out .= $this->coerceToI64();
                $raw = $this->lastValue;
                $out .= $this->rcRetainByType($n->value, $raw, $propType, 4);
                $this->lastValue = $raw;
                $this->lastValueType = 'i64';
                $out .= $this->coerceToPtr();
                $out .= $this->boxForViewSlot($n->value->type, $n->value);
                $val = $this->lastValue;
                $res = $raw;
                $resTy = 'i64';
            } elseif ($vk === Type::KIND_STRING || $vk === Type::KIND_OBJ || $vk === Type::KIND_CLOSURE
                || $vk === Type::KIND_UNION) {
                // rc-managed payload (string/object/closure, and an object UNION,
                // which is the same bare object pointer) — retain the RAW ptr
                // before boxing (a tagged cell would mis-locate the rc header).
                // A union fell to the scalar arm: boxed, never retained, and the
                // holder's drop freed an object its source still owned.
                $out .= $this->coerceToI64();
                $raw = $this->lastValue;
                $out .= $this->rcRetainByType($n->value, $raw, $propType, 4);
                $this->lastValue = $raw;
                $this->lastValueType = 'i64';
                $out .= $this->boxToCell($n->value->type, $n->value);
                $val = $this->lastValue;
                $res = $raw;
                $resTy = 'i64';
            } else {
                // Non-rc scalar (int/float/bool/null) — box, no retain. The
                // pre-box register is captured in its NATURAL repr (a float is
                // still a double here; coercing first would hand box_float an
                // integer bit pattern).
                $res = $this->lastValue;
                $resTy = $this->lastValueType;
                $out .= $this->boxToCell($n->value->type, $n->value);
                $val = $this->lastValue;
            }
        } elseif (($n->value->type->kind === Type::KIND_ARRAY && $n->value->type->element !== null
            && $this->isEnumType($n->value->type->element)
            && $propType !== null && $propType->kind === Type::KIND_ARRAY
            && ($propType->element === null || !$this->isEnumType($propType->element)))
            || ($this->enumOrdinalsIntoErased($n->value->type, $propType ?? Type::unknown())
                && $this->slotIsArrayHinted($n->object, $n->property, $propType))) {
            // Enum ordinals into an array slot whose element is NOT that enum
            // (a trait-imported `$levels = [...]` types as `vec[cell]`, a bare
            // `array` property erases): the reader decodes each word as a cell,
            // so rebuild with singletons and strip the tag. The rebuilt buffer
            // is fresh — no retain.
            $out .= $this->rebuildEnumOrdinals($n->value);
            $val = $this->lastValue;
            $res = $val;
            $resTy = 'i64';
        } else {
            // A CELL value stored into a CONCRETE-typed property must be
            // UNBOXED, or the tagged bits land in the slot and read back as
            // nonsense: `private int $n` assigned from an `int|object` union
            // parameter returned -4222124650659837 instead of 3. This is the
            // property-slot analogue of the cell unboxing already done on the
            // `return` path and per-element in emitStoreElementUnified;
            // unboxCellToType no-ops for a non-concrete target.
            if ($n->value->type->kind === Type::KIND_CELL) {
                if ($this->slotIsArrayHinted($n->object, $n->property, $propType)) {
                    // A bare `array` hint erases to KIND_UNKNOWN (LowerTypes has no
                    // branch for it), so unboxCellToType would no-op and the TAGGED
                    // word would land in a slot every reader treats as a raw
                    // pointer — `$this->aliases = is_array($a) ? $a : $list;` with
                    // an `iterable` param stored a cell, and the getter's caller
                    // inttoptr'd 0xFFF7… straight into the array runtime. Strip to
                    // the payload, the same repr `clone` already assumes for an
                    // array-hinted slot.
                    $out .= $this->unboxCellToType(Type::vec(Type::unknown()));
                } elseif ($propType !== null) {
                    $pcls = $n->object->type->class ?? '';
                    $this->unboxPropCtx = $pcls !== '' ? $pcls . '::$' . $n->property : '';
                    $out .= $this->unboxCellToType($propType);
                    $this->unboxPropCtx = '';
                }
            }
            $out .= $this->coerceToI64();
            $val = $this->lastValue;
            $out .= $this->rcRetainByType($n->value, $val, $this->propStoreRetainType($n), 4);
            $res = $val;
            $resTy = 'i64';
        }
        $out .= $this->propSlotGep($n->object, $objPtr, $n->property);
        $gep = $this->lastValue;
        $out .= $this->emitLazyStoreGate($objPtr, $this->initMapHolder($n->object, $n->property), $n->property,
            $this->propertyOffsetOrNull($n->object, $n->property) ?? -1, $gep);
        $out .= $this->emitReadonlyReinitGuard($n, $objPtr, $gep);
        // Release-before-overwrite. A LOCAL slot has always dropped its previous
        // value; a property slot never has, so every rc value an overwritten
        // property leaves behind is immortal — 191.7 MB at 100k iterations of
        // `$o->arr = fresh()`, 761.3 MB at 400k, where the same value into a local
        // is flat and php is flat ({@see tools/prof/propleak.php}).
        //
        // AFTER the retain above and BEFORE the store, which is what makes
        // `$this->a = $this->a` safe: the new value is at +1 before the old one
        // drops, so a self-assignment goes 1 -> 2 -> 1 instead of freeing itself.
        // A slot a `&` promoted ({@see EmitLlvm::$refCellPropNames}) holds
        // `cell(REF, box)`: the store goes THROUGH to the box, which takes the
        // count the value already carries.
        $thruDone = '';
        if ($this->propMayHoldRef($n->object, null, $n->property) && $propType !== null
            && $propType->kind === Type::KIND_CELL) {
            $wt = $this->ssa->allocReg();
            $out .= '  ' . $wt . ' = call i1 @__mir_ref_slot_store(ptr ' . $gep . ', i64 ' . $val . ")\n";
            $plainL = $this->ssa->allocLabel('refprop.plain');
            $thruDone = $this->ssa->allocLabel('refprop.done');
            $out .= '  br i1 ' . $wt . ', label %' . $thruDone . ', label %' . $plainL . "\n";
            $out .= $plainL . ":\n";
        }
        // Load old, store new, release old — php's order: a destructor the
        // release runs already sees the new value in the slot.
        $drop = $this->propSlotDropsOldValue($n, $propType);
        $old = '';
        if ($drop !== '') {
            $old = $this->ssa->allocReg();
            $out .= '  ' . $old . ' = load i64, ptr ' . $gep . "\n";
        }
        $out .= $this->emitSlotStore(
            $gep,
            $this->slotHolder($n->object, $n->property),
            $n->property,
            $val,
        );
        if ($old !== '') { $out .= $this->rcReleaseReg($old, $drop); }
        if ($thruDone !== '') {
            $out .= '  br label %' . $thruDone . "\n" . $thruDone . ":\n";
        }
        $out .= $this->emitInitMark($objPtr, $this->initMapHolder($n->object, $n->property), $n->property,
            $this->propertyOffsetOrNull($n->object, $n->property) ?? -1, $gep);
        $this->noteCellSinkStored($val);
        $this->lastValue = $res;
        $this->lastValueType = $resTy;
        return $out;
    }

    /**
     * `$o->p = &$v`: the slot is REBOUND to the reference, not written through
     * whatever reference it held. The slot receives `cell(REF, box)` and the
     * count on the box that goes with it; what it held before is given back by
     * tag. Only a statically known class whose slot is a boxed `mixed` / untyped
     * cell can hold the REF cell ({@see EmitLlvm::$refCellPropNames} makes every
     * reader of that name decode it). Any other slot falls back to the old
     * value copy (open: typed-property reference repr).
     */
    private function emitRebindProperty(\Compile\Mir\StoreProperty $n): string
    {
        $cls = $n->object->type->class ?? '';
        $known = $cls !== '' && isset($this->classes[$cls]) && $n->object->type->kind !== Type::KIND_UNION;
        if ($known && $this->canRebindSlot($this->classes[$cls], $n->property)) {
            $out = $this->emitNode($n->object);
            $out .= $this->coerceToPtr();
            return $out . $this->emitRebindSlot($n, $this->classes[$cls], $this->lastValue);
        }
        // No slot representation for a reference (typed / hooked / dynamic
        // property): keep the value-copy binding. Symfony's `private array
        // $sections` bound to a by-ref ctor param relies on it compiling.
        $copy = new \Compile\Mir\StoreProperty(
            $n->object, $n->property, \Compile\Mir\Walk::children($n->value)[0], $n->type, $n->bypassHook,
        );
        $holders = [];
        // an erased receiver in a plain local (re-read by the fallback): rebind per runtime class
        if (!$known && $n->object->kind === Node::KIND_LOAD_LOCAL) {
            foreach ($this->fixedPropertyHolders($n->property) as $cd) {
                if ($this->canRebindSlot($cd, $n->property)) { $holders[] = $cd; }
            }
        }
        if ($holders === []) { return $this->emitStoreProperty($copy); }
        $out = $this->emitObjPtrOf($n->object);
        $objPtr = $this->lastValue;
        $out .= $this->emitLoadClassId($objPtr);
        $cid = $this->classIdReg;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $end = $this->ssa->allocLabel('rb.end');
        $def = $this->ssa->allocLabel('rb.default');
        $switch = '  switch i64 ' . $cid . ', label %' . $def . " [\n";
        $bodies = '';
        foreach ($holders as $cd) {
            $lbl = $this->ssa->allocLabel('rb.case');
            $switch .= '    i64 ' . (string)$cd->classId . ', label %' . $lbl . "\n";
            $bodies .= $lbl . ":\n" . $this->emitRebindSlot($n, $cd, $objPtr);
            $bodies .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $bodies .= '  br label %' . $end . "\n";
        }
        $out .= $switch . "  ]\n" . $bodies . $def . ":\n";
        $out .= $this->emitStoreProperty($copy);
        $out .= $this->coerceToI64();
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $end . "\n" . $end . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    private function canRebindSlot(\Compile\Mir\ClassDef $cd, string $prop): bool
    {
        return $cd->propertyOffset($prop) >= 0 && $cd->propertyWidth($prop) === 8
            && !isset($cd->propHooks[$prop])
            && $this->cellPropBoxed($cd->propertyTypes[$prop] ?? null, $cd->name, $prop);
    }

    /** The slot of `$cd` at `$objPtr` takes the REF cell; what it held is given back. Answers the referenced value. */
    private function emitRebindSlot(\Compile\Mir\StoreProperty $n, \Compile\Mir\ClassDef $cd, string $objPtr): string
    {
        $out = $this->emitNode($n->value);
        $out .= $this->coerceToI64();
        $ref = $this->lastValue;
        $this->rt->needsRc = true;
        $this->rt->needsRefCells = true;
        $out .= '  call void @__mir_cell_retain(i64 ' . $ref . ")\n";
        $off = $cd->propertyOffset($n->property);
        $gep = $this->ssa->allocReg();
        $out .= '  ' . $gep . ' = getelementptr inbounds i8, ptr ' . $objPtr . ', i64 ' . (string)$off . "\n";
        $old = $this->ssa->allocReg();
        $out .= '  ' . $old . ' = load i64, ptr ' . $gep . "\n";
        $out .= '  store i64 ' . $ref . ', ptr ' . $gep . "\n";
        $out .= $this->emitInitMark($objPtr, $cd, $n->property, $off, $gep);
        $out .= $this->rcReleaseReg($old, 'cell');
        $this->rt->needsTagged = true;
        $d = $this->ssa->allocReg();
        $out .= '  ' . $d . ' = call i64 @__manticore_deref(i64 ' . $ref . ")\n";
        $this->lastValue = $d;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * IR for `$o->s = $o->s . rhs` as an in-place amortized append, or null when
     * the store is not that shape.
     *
     * The property twin of {@see EmitLlvmLocals::emitSelfAppend}, sharing its
     * helper and its ownership contract: `__mir_str_append` mutates in place when
     * the slot is sole owner with spare capacity, else grows and RELEASES the old
     * buffer — so this path deliberately emits no release-before-overwrite and no
     * retain. The slot holds the object's single reference, which is exactly the
     * rc==1 the in-place path needs.
     *
     * The gates are narrow on purpose:
     *   - the receiver must be the SAME plain local on both sides, so the object
     *     is evaluated once and the read and the write cannot address different
     *     objects (`$a->s = $b->s . x` is not an append);
     *   - the slot must be a plain full-width string, never a boxed cell property
     *     (a tagged word is not a string pointer) and never a narrowed slot;
     *   - the property must have a real offset — a dynamic/bag property has
     *     already been routed above, and the offset fallback would blind-write
     *     slot 16.
     * Anything else falls through to the general store, which is merely slower.
     */
    private function selfAppendProperty(\Compile\Mir\StoreProperty $n): ?string
    {
        $sv = $n->value;
        if ($sv->kind !== Node::KIND_CONCAT || $sv->type->kind !== Type::KIND_STRING) {
            return null;
        }
        if ($n->object->kind !== Node::KIND_LOAD_LOCAL) {
            return null;
        }
        $cls = $n->object->type->class ?? '';
        if ($cls === '' || !isset($this->classes[$cls])) { return null; }
        $cd = $this->classes[$cls];
        if ($cd->propertyOffset($n->property) < 0) { return null; }
        if ($cd->propertyWidth($n->property) !== 8) { return null; }
        $propType = $cd->propertyTypes[$n->property] ?? null;
        if ($propType === null || $propType->kind !== Type::KIND_STRING) { return null; }
        if ($this->cellPropBoxed($propType, $cls, $n->property)) { return null; }
        // A slot that may still be uninitialized reads through the general path,
        // which tests (and then sets) its init bit.
        if ($cd->initMapBit($n->property) >= 0) { return null; }

        $ops = [];
        $this->flattenConcat($sv, $ops);
        $ops = $this->mergeAdjacentStrConsts($ops);
        if (\count($ops) < 2) { return null; }
        $op0 = $ops[0];
        if ($op0->kind !== Node::KIND_PROPERTY_ACCESS
            || $op0->property !== $n->property
            || $op0->type->kind !== Type::KIND_STRING
            || $op0->object->kind !== Node::KIND_LOAD_LOCAL
            || $op0->object->name !== $n->object->name) {
            return null;
        }
        // Rebuild `a . b . …` as ONE right-hand operand, exactly as the local
        // path does, so a multi-way self-append still takes the fast route.
        $rest = $ops[1];
        $k = \count($ops);
        for ($j = 2; $j < $k; $j = $j + 1) {
            $rest = new \Compile\Mir\Concat($rest, $ops[$j]);
        }

        $this->rt->needsStrAppend = true;
        $this->rt->needsStrRc = true;
        $this->rt->needsConcat = true;
        $out = $this->emitNode($n->object);
        $out .= $this->coerceToPtr();
        $objPtr = $this->lastValue;
        // The rhs is evaluated BEFORE the slot is loaded: it may itself touch the
        // property (`$this->s = $this->s . $this->flush()`), and the append must
        // see the slot as that left behind it.
        $out .= $this->emitNode($rest);
        $out .= $this->coerceToStr($rest, false);
        $rp = $this->lastValue;
        $gep = $this->ssa->allocReg();
        $out .= '  ' . $gep . ' = getelementptr inbounds i8, ptr ' . $objPtr
              . ', i64 ' . (string)$cd->propertyOffset($n->property) . "\n";
        $curI = $this->ssa->allocReg();
        $out .= '  ' . $curI . ' = load i64, ptr ' . $gep . "\n";
        $curP = $this->ssa->allocReg();
        $out .= '  ' . $curP . ' = inttoptr i64 ' . $curI . " to ptr\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @__mir_str_append(ptr ' . $curP
              . ', ptr ' . $rp . ")\n";
        $out .= $this->concatTempRelease($rest, $rp);
        $ri = $this->ssa->allocReg();
        $out .= '  ' . $ri . ' = ptrtoint ptr ' . $reg . " to i64\n";
        $out .= '  store i64 ' . $ri . ', ptr ' . $gep . "\n";
        $this->lastValue = $ri;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * Whether `$def` renders as a LINK-TIME constant, i.e. whether
     * {@see globalInit} can express it. Anything else (an array literal
     * default — `public static array $xs = []` — the only non-constant a
     * global cell can carry) falls back to `0` there and MUST instead be
     * built at run time by {@see emitGlobalRuntimeInits}. Without that the
     * cell stays 0 and the first `Class::$xs[] = v` appends onto a NULL
     * array pointer (SIGSEGV), while a read renders `int(0)`, not `[]`.
     */
    private function globalInitIsConst(Node $def): bool
    {
        $k = $def->kind;
        return $k === Node::KIND_INT_CONST || $k === Node::KIND_BOOL_CONST
            || $k === Node::KIND_STRING_CONST || $k === Node::KIND_FLOAT_CONST || self::globalInitEmptyArray($def);
    }

    /**
     * `static array $xs = []`: the immortal empty singleton as a link-time constant, not the zero word — a library
     * runs no runtime initialiser, and a null array pointer is a `?array`'s null (#824).
     */
    private static function globalInitEmptyArray(Node $def): bool
    {
        return $def instanceof \Compile\Mir\ArrayLit && $def->elements === [] && \Compile\Debug::$emptyArraySingleton;
    }

    /**
     * Constant initialiser text for a module global cell. Cells are
     * uniform i64; string defaults become a `ptrtoint` constexpr of
     * an interned `@.str.N`, floats the raw 64-bit pattern.
     */
    private function globalInit(Node $def): string
    {
        $k = $def->kind;
        if ($k === Node::KIND_INT_CONST)  { return (string)$def->value; }
        if ($k === Node::KIND_BOOL_CONST) { return $def->value ? '1' : '0'; }
        if ($k === Node::KIND_STRING_CONST) {
            $id = $this->pool->intern($def->value);
            return 'ptrtoint (ptr ' . $this->strLitId($id) . ' to i64)';
        }
        if ($k === Node::KIND_FLOAT_CONST) {
            return 'bitcast (double ' . $this->formatFloat($def->value) . ' to i64)';
        }
        if (self::globalInitEmptyArray($def)) { return 'ptrtoint (ptr ' . $this->emptyArraySingletonPtr() . ' to i64)'; }
        return '0';
    }

    private function emitStaticLocalDecl(\Compile\Mir\StaticLocalDecl_ $n): string
    {
        if ($n->guard === '' || $n->init === null) {
            return '';
        }
        // Once-init guard: `if (guard == 0) { cell = init; guard = 1; }`.
        $g = $this->ssa->allocReg();
        $cond = $this->ssa->allocReg();
        $doLbl = $this->ssa->allocLabel('slinit');
        $skipLbl = $this->ssa->allocLabel('slskip');
        $out = '  ' . $g . ' = load i64, ptr ' . $n->guard . "\n";
        $out .= '  ' . $cond . ' = icmp eq i64 ' . $g . ", 0\n";
        $out .= '  br i1 ' . $cond . ', label %' . $doLbl . ', label %' . $skipLbl . "\n";
        $out .= $doLbl . ":\n";
        $out .= $this->emitNode($n->init);
        // A cell slot holds the initialiser BOXED — the stores that made it a
        // cell write cells, and every read decodes one.
        if ($n->type->kind === Type::KIND_CELL && $n->init->type->kind !== Type::KIND_CELL) {
            $out .= $this->boxToCell($n->init->type, $n->init);
        } elseif (\Compile\Mir\Ownership::needsCellify($n->type, $n->init->type)) {
            // A cell-ELEMENT slot ({@see InferScans::scanStaticLocalTypes})
            // holds the concrete-element initialiser rebuilt boxed.
            $out .= $this->emitCellifyArrayRaw($n->init->type->element ?? Type::unknown(),
                $this->cellifySourceFlavor($n->init));
            $out .= $this->coerceToI64();
        } else {
            $out .= $this->coerceToI64();
        }
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $n->cell . "\n";
        $out .= '  store i64 1, ptr ' . $n->guard . "\n";
        $out .= '  br label %' . $skipLbl . "\n";
        $out .= $skipLbl . ":\n";
        return $out;
    }


    /** `$y = &$x` — point the target's slot at the source's slot. */
    private function emitRefAlias(RefAlias_ $n): string
    {
        if (isset($this->locals->aliasBoxNames[$n->target]) && !$this->gen->inGenerator
            && isset($this->locals->ownedBoxes[$n->target]) && isset($this->locals->slots[$n->source])
            && isset($this->locals->refLocals[$n->source])) {
            return $this->emitRefAliasBox($n);
        }
        if (isset($this->locals->globalBacked[$n->source])) {
            // The source is not a stack slot at all: a `global $x` name — and a
            // SUPERGLOBAL is only an implicit one — is backed by a module cell
            // ({@see LocalSlots::$globalBacked}), which both Load and Store
            // consult AHEAD of `$slots`. Aliasing therefore means naming the
            // same cell; matching on `$slots` alone left the target owning its
            // own alloca, so every write through the alias was invisible to the
            // global and to every other scope sharing it.
            // `$session = &$_SESSION;` (symfony NativeSessionStorage) is this.
            $this->locals->globalBacked[$n->target] = $this->locals->globalBacked[$n->source];
            if (isset($this->locals->globalBackedType[$n->source])) {
                $this->locals->globalBackedType[$n->target] = $this->locals->globalBackedType[$n->source];
            }
        } elseif (isset($this->locals->slots[$n->source])) {
            // Remember what the target owned, so `unset($target)` can hand it
            // back instead of zeroing the slot both names now share.
            $this->locals->aliasLocals[$n->target] = $this->locals->slots[$n->target] ?? '';
            $this->locals->slots[$n->target] = $this->locals->slots[$n->source];
            // A by-ref name rebound leaves the caller's variable alone; it
            // follows the source's binding kind from here on.
            if ($n->target !== $n->source) {
                if (isset($this->locals->refLocals[$n->source])) {
                    $this->locals->refLocals[$n->target] = true;
                    if (isset($this->locals->refParamTypes[$n->source])) {
                        $this->locals->refParamTypes[$n->target] = $this->locals->refParamTypes[$n->source];
                    }
                } else {
                    unset($this->locals->refLocals[$n->target], $this->locals->refParamTypes[$n->target]);
                }
            }
        }
        // The name leaves the box it was bound to, and php drops that binding
        // NOW: whatever else still holds the box keeps it, and if nothing does
        // its value dies here. The frame's count goes with it; the alloca is
        // cleared so no later exit gives it back twice.
        $out = '';
        if ($n->target !== $n->source && isset($this->locals->elemRefBoxes[$n->target])) {
            $eo = $this->locals->elemRefBoxes[$n->target];
            $eb = $this->ssa->allocReg();
            $out .= '  ' . $eb . ' = load ptr, ptr ' . $eo . "\n";
            $out .= '  call void @__mir_ref_release(ptr ' . $eb . ")\n";
            $out .= '  store ptr null, ptr ' . $eo . "\n";
        }
        if ($n->target !== $n->source && isset($this->locals->ownedBoxes[$n->target])) {
            $out .= $this->ownedBoxReleaseIr($n->target, false);
            $out .= '  store ptr null, ptr ' . $this->locals->ownedBoxes[$n->target] . "\n";
        }
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `$y = &$x` over two boxed names ({@see LocalSlots::aliasBoxNames}): `$y`
     * takes a count on the box `$x`'s slot points at and gives back the one it
     * held, so the binding is a run-time value that follows control flow. The
     * box `$x` points at may be an element's, which `$x` co-owns.
     */
    private function emitRefAliasBox(RefAlias_ $n): string
    {
        $sv = $this->ssa->allocReg();
        $out = '  ' . $sv . ' = load i64, ptr ' . $this->locals->slots[$n->source] . "\n";
        $sp = $this->ssa->allocReg();
        $out .= '  ' . $sp . ' = inttoptr i64 ' . $sv . " to ptr\n";
        $out .= '  call void @__mir_ref_retain(ptr ' . $sp . ")\n";
        if (isset($this->locals->elemRefBoxes[$n->target])) {
            $eo = $this->locals->elemRefBoxes[$n->target];
            $eb = $this->ssa->allocReg();
            $out .= '  ' . $eb . ' = load ptr, ptr ' . $eo . "\n";
            $out .= '  call void @__mir_ref_release(ptr ' . $eb . ")\n";
            $out .= '  store ptr null, ptr ' . $eo . "\n";
        }
        $out .= $this->ownedBoxReleaseIr($n->target, false);
        $out .= '  store ptr ' . $sp . ', ptr ' . $this->locals->ownedBoxes[$n->target] . "\n";
        $out .= '  store i64 ' . $sv . ', ptr ' . $this->locals->slots[$n->target] . "\n";
        $this->locals->refParamTypes[$n->target] = Type::cell();
        $this->rt->needsRefCells = true;
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /** `$r = &fn(...)` — store the by-ref return address into $r's slot. */
    private function emitRefBind(RefBind_ $n): string
    {
        $this->leaveGlobalForRef($n->target, $n->call->type);
        if (!isset($this->locals->slots[$n->target])) {
            $slot = $this->ssa->allocReg();
            $this->locals->slots[$n->target] = $slot;
            $out = '  ' . $slot . " = alloca i64\n";
        } else {
            $out = '';
        }
        $this->rawRefCall = true;
        $out .= $this->emitNode($n->call);
        $this->rawRefCall = false;
        $out .= $this->coerceToI64();
        $addr = $this->lastValue;
        $ap = $this->ssa->allocReg();
        $this->rt->needsRefCells = true;
        $out .= '  ' . $ap . ' = inttoptr i64 ' . $addr . " to ptr\n";
        $out .= '  call void @__mir_ref_keep(ptr ' . $ap . ")\n";
        $out .= '  store i64 ' . $addr . ', ptr ' . $this->locals->slots[$n->target] . "\n";
        $this->locals->refLocals[$n->target] = true;
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /** `$r = &$obj->prop` / `$r = &$a[$k]` — store the container slot's ADDRESS
     *  into $r's slot and mark $r a ref local, so later reads/writes of $r deref
     *  the address (aliasing the property / element). Falls back to a value copy
     *  when the lvalue is not addressable (unknown class / non-vec element). */
    private function emitRefAddr(RefAddr_ $n): string
    {
        $this->leaveGlobalForRef($n->target, $n->lvalue->type);
        if (!isset($this->locals->slots[$n->target])) {
            $slot = $this->ssa->allocReg();
            $this->locals->slots[$n->target] = $slot;
            $out = '  ' . $slot . " = alloca i64\n";
        } else {
            $out = '';
        }
        // An element of a cell-channel array is PROMOTED into a reference box,
        // not aliased by address: the address points into the buffer and the
        // next insert relocates it, so `$r = &$a[0]; $a[] = …; $r = 5;` wrote
        // into the freed old buffer. The frame co-owns the box while `$r` is
        // bound to it ({@see EmitLlvmModule::emitElemRefBoxSlots}). A raw-channel
        // element keeps the address alias.
        $lv = $n->lvalue;
        if ($lv->kind === Node::KIND_ARRAY_ACCESS && $lv instanceof \Compile\Mir\ArrayAccess_
            && isset($this->locals->elemRefBoxes[$n->target])) {
            $lel = $lv->array->type->element ?? null;
            $lek = $lel === null ? Type::KIND_UNKNOWN : $lel->kind;
            $bir = ($lek === Type::KIND_CELL || $lek === Type::KIND_UNKNOWN) ? $this->elemRefBoxAddr($lv) : null;
            if ($bir !== null) {
                $out .= $bir;
                $bxi = $this->lastValue;
                $bxp = $this->ssa->allocReg();
                $out .= '  ' . $bxp . ' = inttoptr i64 ' . $bxi . " to ptr\n";
                $out .= '  call void @__mir_ref_retain(ptr ' . $bxp . ")\n";
                $own = $this->locals->elemRefBoxes[$n->target];
                $old = $this->ssa->allocReg();
                $out .= '  ' . $old . ' = load ptr, ptr ' . $own . "\n";
                $out .= '  call void @__mir_ref_release(ptr ' . $old . ")\n";
                $out .= '  store ptr ' . $bxp . ', ptr ' . $own . "\n";
                $out .= '  store i64 ' . $bxi . ', ptr ' . $this->locals->slots[$n->target] . "\n";
                $this->rt->needsRefCells = true;
                $this->locals->refLocals[$n->target] = true;
                $this->locals->refParamTypes[$n->target] = Type::cell();
                $this->lastValue = '0';
                $this->lastValueType = 'i64';
                return $out;
            }
        }
        $addrIr = $this->byRefAddrOf($n->lvalue);
        if ($addrIr === null) {
            // Not addressable — degrade to a value copy (non-crashing).
            $out .= $this->emitNode($n->lvalue);
            $out .= $this->coerceToI64();
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $this->locals->slots[$n->target] . "\n";
            $this->lastValue = '0';
            $this->lastValueType = 'i64';
            return $out;
        }
        $out .= $addrIr;
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $this->locals->slots[$n->target] . "\n";
        $this->locals->refLocals[$n->target] = true;
        // The TARGET's type, not just its address. A store through a reference
        // has to match what the aliased slot's own reader expects, and the store
        // path already knows how to do that — it just keyed off refParamTypes,
        // which until now only a by-ref PARAMETER filled in. Without this a
        // reference to a cell slot (`public static mixed $x`) wrote a raw word
        // into a self-describing slot and the next tag-decoding read saw a
        // denormal. The address was never the hard part.
        $this->locals->refParamTypes[$n->target] = $n->erased ? Type::unknown() : $n->lvalue->type;
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `&<lvalue>` as a VALUE — a cell tagged {@see \Compile\MemoryAbi::
     * CELL_TAG_REF} whose payload is the address of the reference's box.
     *
     * The create seam is small because the address is not the hard part and
     * never was ({@see emitRefAddr}'s own lesson): {@see byRefAddrOf} already
     * answers it for a local, a property, a static property and an element, and
     * a promoted local's slot already holds its BOX address rather than its
     * value, so the same arm yields the box. All this adds is the tag.
     *
     * A source that is not addressable is REFUSED rather than degraded. A silent
     * value copy is what `[&$a, &$b]` did before it was made an error, and every
     * write through the reference would be lost — see docs/design/
     * reference-cells.md and finding `parser-ref-in-array-literal`.
     */
    private function emitRefCell(\Compile\Mir\RefCell_ $n): string
    {
        // ⚠ Via Walk, not `$n->refSource`: this file is a TRAIT, and a field read
        // narrowed inside a trait does not resolve to the right offset natively.
        // See the note in EmitLlvmLocals::preallocateLocals.
        $rcKids = \Compile\Mir\Walk::children($n);
        $src = $rcKids[0];
        // An ARRAY ELEMENT source does not take the element's address. That
        // address points INTO the buffer and the next insert relocates it —
        // fine for the short-lived alias `$r = &$a[$k]`, fatal for a reference
        // STORED in another array. The element is promoted instead: moved into
        // an off-buffer box, the slot overwritten with cell(REF, box), and the
        // box is what this cell points at ({@see UnifiedArrayRuntime::emitRefBox}).
        if ($src->kind === Node::KIND_ARRAY_ACCESS) {
            $addrIr = $this->elemRefBoxAddr($src);
        } else {
            // A PROPERTY source answers its promoted BOX here, not its slot
            // ({@see EmitLlvmLocals::byRefAddrOf}).
            $addrIr = $this->byRefAddrOf($src);
            // A `$GLOBALS`-viewed global (`$GLOBALS['bar'] = …; f([&$bar])`): its
            // module cell holds the value BOXED, which is what a REF cell's
            // readers expect of its target. byRefAddrOf refuses it only for a raw
            // by-ref parameter, which would write an untagged word there.
            if ($addrIr === null && $src instanceof \Compile\Mir\LoadLocal && $this->isGlobalsViewName($src->name)) {
                $gcell = $this->locals->globalBacked[$src->name] ?? '';
                if ($gcell !== '') {
                    $ga = $this->ssa->allocReg();
                    $addrIr = '  ' . $ga . ' = ptrtoint ptr ' . $gcell . " to i64\n";
                    $this->lastValue = $ga;
                    $this->lastValueType = 'i64';
                }
            }
        }
        if ($addrIr === null) {
            throw new \RuntimeException(
                'unsupported: cannot take a storable reference to this expression ('
                . ($src instanceof \Compile\Mir\LoadLocal ? '$' . $src->name : $src->kind)
                . ') — it has no address, so the reference would be a copy and every '
                . 'write through it would be lost'
            );
        }
        $out = $addrIr;
        $this->rt->needsRefCells = true;
        // A local bound to an ADDRESS it does not own — a by-ref parameter, a
        // `$r = &…` alias — may point at a caller's slot, a scratch slot or a
        // buffer element, none of which outlives the reference being STORED.
        // The stored REF cell must point at a counted box instead
        // (docs/design/reference-cells.md, "A stored reference to a by-ref param").
        if ($src->kind === Node::KIND_LOAD_LOCAL && isset($this->locals->refLocals[$src->name])
            && !isset($this->locals->ownedBoxes[$src->name])) {
            $pk = ($this->locals->refParamTypes[$src->name] ?? Type::unknown())->kind;
            if ($pk === Type::KIND_CELL) {
                // A CELL slot: share the box behind it, or box a copy.
                $ap = $this->ssa->allocReg();
                $out .= '  ' . $ap . ' = inttoptr i64 ' . $this->lastValue . " to ptr\n";
                $ab = $this->ssa->allocReg();
                $out .= '  ' . $ab . ' = call ptr @__mir_ref_adopt(ptr ' . $ap . ")\n";
                $ai = $this->ssa->allocReg();
                $out .= '  ' . $ai . ' = ptrtoint ptr ' . $ab . " to i64\n";
                $this->lastValue = $ai;
            } else {
                // A RAW slot (`int &$v`, a bare `array &$a`): it cannot hold
                // `cell(REF, box)` and is never a box (a box is a cell channel,
                // and a raw by-ref param of a cell local gets a scratch slot), so
                // the reference boxes a cell COPY of the current value.
                $pt = $this->locals->refParamTypes[$src->name] ?? Type::unknown();
                $ap = $this->ssa->allocReg();
                $out .= '  ' . $ap . ' = inttoptr i64 ' . $this->lastValue . " to ptr\n";
                $rw = $this->ssa->allocReg();
                $out .= '  ' . $rw . ' = load i64, ptr ' . $ap . "\n";
                $this->lastValue = $rw;
                $this->lastValueType = 'i64';
                if ($pk === Type::KIND_FLOAT) {
                    $d = $this->ssa->allocReg();
                    $out .= '  ' . $d . ' = bitcast i64 ' . $rw . " to double\n";
                    $this->lastValue = $d;
                    $this->lastValueType = 'double';
                }
                $out .= $this->boxToCellShallow($pt);
                $out .= $this->coerceToI64();
                $cv = $this->lastValue;
                $this->rt->needsRc = true;
                $this->rt->needsStrRc = true;
                $out .= '  call void @__mir_cell_retain(i64 ' . $cv . ")\n";
                $ab = $this->ssa->allocReg();
                $out .= '  ' . $ab . ' = call ptr @__mir_ref_fresh(i64 ' . $cv . ")\n";
                $ai = $this->ssa->allocReg();
                $out .= '  ' . $ai . ' = ptrtoint ptr ' . $ab . " to i64\n";
                $this->lastValue = $ai;
            }
        }
        $m = $this->ssa->allocReg();
        $out .= '  ' . $m . ' = and i64 ' . $this->lastValue . ', '
              . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
        $c = $this->ssa->allocReg();
        $out .= '  ' . $c . ' = or i64 ' . $m . ', '
              . (string)\Compile\MemoryAbi::CELL_REF_TAG_BITS . "\n";
        $this->lastValue = $c;
        $this->markCellBoxed($c);
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `&$a[$k]` as a STORABLE reference: the element's BOX address in
     * lastValue (i64), or null when the element is not addressable.
     *
     * The array's static element type must be a CELL channel. The box is a
     * cell channel and every deref hands its contents to a cell consumer, so a
     * raw-elemented array (`int[]`, `string[]`) would put a raw word where a
     * self-describing one is required — the erasure family exactly. That is
     * REFUSED loudly rather than boxed here by the static type: the array's
     * OTHER readers still believe its elements are raw, and one promoted slot
     * would read back as a denormal to every one of them. Retyping the element
     * channel is the promotion analysis docs/design/reference-cells.md asks for.
     */
    private function elemRefBoxAddr(\Compile\Mir\ArrayAccess_ $aa): ?string
    {
        $el = $aa->array->type->element ?? null;
        $elKind = $el === null ? Type::KIND_UNKNOWN : $el->kind;
        if ($elKind !== Type::KIND_CELL && $elKind !== Type::KIND_UNKNOWN) {
            throw new \RuntimeException(
                'unsupported: a storable reference to an element of a ' . $elKind
                . '-elemented array — the element channel is raw, and a reference box is a '
                . 'cell channel. Every other reader of this array would see a denormal. '
                . 'See docs/design/reference-cells.md.'
            );
        }
        // Not arrayElemAddressable: that predicate wants a statically ARRAY
        // base, and the witness base is `mixed` (`$refs = $values` off an
        // untyped param). ref_box unboxes a NaN-boxed array slot itself, so a
        // cell base is fine here as long as the SLOT is addressable.
        // A CELL key (int-or-string at runtime, e.g. `$k` off a foreach over a
        // `mixed` array) dispatches in the runtime, like every other cell-key
        // access; only a float / null-append key has no channel at all.
        $keyKind = $aa->index->kind === Node::KIND_NULL_CONST ? 'append' : $this->arrayElemKeyKind($aa->index);
        if ($keyKind === null && $this->keyRidesCellChannel($aa->index)) { $keyKind = 'cell'; }
        if ($keyKind === null || !$this->containerAddressable($aa->array)) { return null; }
        $bk = $aa->array->type->kind;
        if (!$aa->array->type->isArray() && $bk !== Type::KIND_CELL && $bk !== Type::KIND_UNKNOWN) {
            return null;
        }
        $this->containerCloseIr = '';
        $out = $this->containerCellPtr($aa->array);
        $close = $this->containerCloseIr;
        $this->containerCloseIr = '';
        if ($out === null) { return null; }
        $slotPtr = $this->lastValue;
        $bx = $this->ssa->allocReg();
        if ($keyKind === 'append') {
            $out .= '  ' . $bx . ' = call ptr @__mir_array_ref_box_append(ptr ' . $slotPtr . ")\n";
        } elseif ($keyKind === 'cell') {
            $this->rt->needsCellKey = true;
            $out .= $this->emitNode($aa->index);
            $out .= $this->coerceToI64();
            $out .= '  ' . $bx . ' = call ptr @__mir_array_ref_box_cell(ptr ' . $slotPtr
                  . ', i64 ' . $this->lastValue . ")\n";
        } elseif ($keyKind === 'str') {
            $out .= $this->emitNode($aa->index);
            $out .= $this->coerceToPtr();
            $out .= '  ' . $bx . ' = call ptr @__mir_array_ref_box_str(ptr ' . $slotPtr
                  . ', ptr ' . $this->lastValue . ")\n";
        } else {
            $out .= $this->emitNode($aa->index);
            $out .= $this->coerceToI64();
            $out .= '  ' . $bx . ' = call ptr @__mir_array_ref_box(ptr ' . $slotPtr
                  . ', i64 ' . $this->lastValue . ")\n";
        }
        $out .= $close;
        $addr = $this->ssa->allocReg();
        $out .= '  ' . $addr . ' = ptrtoint ptr ' . $bx . " to i64\n";
        $this->lastValue = $addr;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** Bag byte offset for an object node's class (stdClass default). */
    private function bagOffsetOf(Node $obj): int
    {
        $cls = $obj->type->class ?? '';
        if ($cls !== '' && isset($this->classes[$cls]) && $this->classes[$cls]->usesBag()) {
            return $this->classes[$cls]->bagOffset();
        }
        $std = $this->classes['stdClass'] ?? null;
        return $std === null ? 16 : $std->bagOffset();
    }

    /**
     * Emit `$obj` and leave its INSTANCE POINTER in lastValue. A CELL receiver
     * carries a NaN-boxed word, so it must have the tag stripped — a bare
     * `coerceToPtr` inttoptr's the tagged value and every offset computed from
     * it (a bag slot, a class_id load) lands in the weeds.
     *
     * The one owner of "object node → pointer"; {@see emitCellStoreProperty} had
     * the only correct copy of this and the two dyn-property dispatch fallbacks
     * did not, which made `$o->$k = $v` on a `mixed` stdClass a wild write.
     */
    private function emitObjPtrOf(Node $obj): string
    {
        $out = $this->emitNode($obj);
        $k = $obj->type->kind;
        if ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN) {
            return $out . $this->cellToPtr();
        }
        return $out . $this->coerceToPtr();
    }

    /** Emit the object → bag-assoc ptr; leaves bag ptr + slot gep regs. */
    private function emitBagPtr(Node $objNode, string $objPtr, int $bagOff): string
    {
        return $this->emitBagPtrAt($objPtr, $bagOff);
    }

    /** The bag pointer from a raw object pointer. {@see emitBagPtr}'s node
     *  parameter was never read; this is that function without it, so a caller
     *  holding only `%obj` can use it. */
    private function emitBagPtrAt(string $objPtr, int $bagOff): string
    {
        $bg = $this->ssa->allocReg();
        $out = '  ' . $bg . ' = getelementptr inbounds i8, ptr ' . $objPtr
             . ', i64 ' . (string)$bagOff . "\n";
        $bagI = $this->ssa->allocReg();
        $out .= '  ' . $bagI . ' = load i64, ptr ' . $bg . "\n";
        $bagP = $this->ssa->allocReg();
        $out .= '  ' . $bagP . ' = inttoptr i64 ' . $bagI . " to ptr\n";
        $this->bagSlotReg = $bg;
        $this->bagPtrReg = $bagP;
        return $out;
    }

    /** {@see emitBagPtrAt} for an object of UNKNOWN class: every bag class puts
     *  its bag after its OWN slots, so the byte offset is picked by class_id
     *  ({@see bagOfClassArms}); classes at stdClass's offset take the default. */
    private function emitBagPtrByClassId(string $objPtr): string
    {
        $std = $this->classes['stdClass'] ?? null;
        $off = (string)($std === null ? 16 : $std->bagOffset());
        $out = '';
        $arms = $this->bagOfClassArms();
        if ($arms !== []) {
            $out .= $this->emitLoadClassId($objPtr);
            $cid = $this->classIdReg;
            foreach ($arms as $cd) {
                $eq = $this->ssa->allocReg();
                $out .= '  ' . $eq . ' = icmp eq i64 ' . $cid . ', ' . (string)$cd->classId . "\n";
                $sel = $this->ssa->allocReg();
                $out .= '  ' . $sel . ' = select i1 ' . $eq . ', i64 ' . (string)$cd->bagOffset() . ', i64 ' . $off . "\n";
                $off = $sel;
            }
        }
        $bg = $this->ssa->allocReg();
        $out .= '  ' . $bg . ' = getelementptr inbounds i8, ptr ' . $objPtr . ', i64 ' . $off . "\n";
        $bagI = $this->ssa->allocReg();
        $out .= '  ' . $bagI . ' = load i64, ptr ' . $bg . "\n";
        $bagP = $this->ssa->allocReg();
        $out .= '  ' . $bagP . ' = inttoptr i64 ' . $bagI . " to ptr\n";
        $this->bagSlotReg = $bg;
        $this->bagPtrReg = $bagP;
        return $out;
    }

    /**
     * `$this` inside a closure that `Closure::bind` / `bindTo` / `call` may
     * rebind: lowering types it from the LEXICAL class, but at run time it is
     * whatever object was bound, so a name-keyed access must dispatch on the
     * object's real class instead of the written-in one.
     */
    private function isRebindableThis(Node $obj): bool
    {
        return $obj->kind === Node::KIND_LOAD_LOCAL && $obj->name === 'this'
            && $this->frame->isClosure && !$this->frame->isPrelude
            && !isset($this->unscopedClosures[$this->frame->name]);
    }
    /**
     * The symbol of `(ptr obj, ptr name) -> i64`: php's "Cannot access" message when
     * the current scope may not reach that property of the object's class, else 0.
     * '' when nothing in the program is out of reach. A class with the magic method
     * is left out.
     * ponytail: php calls the magic for an inaccessible name; here the slot is still
     * read directly, as before this check. Route denied names to the magic when a
     * program depends on it.
     *
     * The message does not depend on the scope, only whether it applies does, and a
     * scope reaches few of the module's non-public properties. So one shared helper
     * per magic answers every candidate, and a scope that may reach some of them gets
     * a small wrapper answering 0 for those first: a copy of the whole table per
     * scope was 4.5 MB of IR each on symfony-demo, 300 MB in all.
     */
    private function propDenyHelper(string $scope, string $magic): string
    {
        $key = '__mc_prop_deny_' . $this->mangle($scope) . $magic;
        if (isset($this->propDenyHelpers[$key])) { return $this->propDenyHelpers[$key]; }
        $shared = $this->propDenySharedHelper($magic);
        if ($shared === '') { return $this->propDenyHelpers[$key] = ''; }
        /** @var array<int, array<string, string>> $allowed */
        $allowed = [];
        foreach ($this->propDenyRows[$magic] as $cid => $props) {
            foreach ($props as $p => $row) {
                if (!$this->accessDenied($row[1], $row[2])) { $allowed[$cid][(string)$p] = '0'; }
            }
        }
        if ($allowed === []) { return $this->propDenyHelpers[$key] = $shared; }
        $sym = '@manticore_' . $key;
        $this->emitPropDenyFn($key, $sym, $allowed, '  %r = tail call i64 ' . $shared . "(ptr %obj, ptr %key)\n  ret i64 %r\n");
        return $this->propDenyHelpers[$key] = $sym;
    }

    /** Every non-public property any scope may be denied, with php's message; '' when there is none. */
    private function propDenySharedHelper(string $magic): string
    {
        $key = '__mc_prop_deny' . $magic;
        if (isset($this->propDenyHelpers[$key])) { return $this->propDenyHelpers[$key]; }
        $holders = $this->methodHolders($magic);
        /** @var array<int, array<string, string[]>> $rows class id => name => [message, visibility, declaring class] */
        $rows = [];
        /** @var array<int, array<string, string>> $answers */
        $answers = [];
        foreach ($this->classes as $cn => $cd) {
            if (isset($holders[$cn])) { continue; }
            foreach ($cd->propertyMeta as $p => $pm) {
                $p = (string)$p;
                if ($cd->isShadowSlot($p) || $pm->isStatic || $pm->visibility === 'public' || $pm->visibility === ''
                    || $pm->declaringClass === '') { continue; }
                // An ancestor's private property is invisible to the subclass, not forbidden.
                if ($pm->visibility === 'private' && $this->accessCanon($pm->declaringClass) !== $this->accessCanon((string)$cn)) { continue; }
                $msg = 'Cannot access ' . $pm->visibility . ' property ' . (string)$cn . '::$' . $p;
                $rows[$cd->classId][$p] = [$msg, $pm->visibility, $pm->declaringClass];
                $answers[$cd->classId][$p] = 'ptrtoint (ptr ' . $this->litStr($msg) . ' to i64)';
            }
        }
        $this->propDenyRows[$magic] = $rows;
        if ($rows === []) { return $this->propDenyHelpers[$key] = ''; }
        $sym = '@manticore_' . $key;
        $this->emitPropDenyFn($key, $sym, $answers, "  ret i64 0\n");
        return $this->propDenyHelpers[$key] = $sym;
    }

    /** `__mc_pdeny_find(key, rows, n) -> i64`: the answer of `key` in a strcmp-sorted `{ name, answer }` table, -1 when absent. */
    private static function propDenyFindIr(): string
    {
        return "define linkonce_odr i64 @__mc_pdeny_find(ptr %key, ptr %rows, i64 %n) {\nentry:\n  br label %loop\n"
            . "loop:\n  %lo = phi i64 [ 0, %entry ], [ %lo1, %right ], [ %lo, %left ]\n"
            . "  %hi = phi i64 [ %n, %entry ], [ %hi, %right ], [ %mid, %left ]\n"
            . "  %more = icmp slt i64 %lo, %hi\n  br i1 %more, label %probe, label %absent\n"
            . "probe:\n  %sum = add i64 %lo, %hi\n  %mid = lshr i64 %sum, 1\n"
            . "  %np = getelementptr inbounds { ptr, i64 }, ptr %rows, i64 %mid, i32 0\n  %name = load ptr, ptr %np\n"
            . "  %c = call i32 @strcmp(ptr %key, ptr %name)\n  %eq = icmp eq i32 %c, 0\n  br i1 %eq, label %found, label %side\n"
            . "side:\n  %lt = icmp slt i32 %c, 0\n  br i1 %lt, label %left, label %right\n"
            . "left:\n  br label %loop\n"
            . "right:\n  %lo1 = add i64 %mid, 1\n  br label %loop\n"
            . "found:\n  %ap = getelementptr inbounds { ptr, i64 }, ptr %rows, i64 %mid, i32 1\n  %a = load i64, ptr %ap\n  ret i64 %a\n"
            . "absent:\n  ret i64 -1\n}\n\n";
    }

    /**
     * `(ptr obj, ptr name) -> i64` answering `$rows[class id][name]`, else running `$miss`.
     * @param array<int, array<string, string>> $rows
     */
    private function emitPropDenyFn(string $key, string $sym, array $rows, string $miss): void
    {
        $this->rt->needsStrcmp = true;
        $oldSsa = $this->ssa;
        $oldClassId = $this->classIdReg;
        $this->ssa = new SsaBuilder();
        $this->ssa->reset();
        $out = 'define internal i64 ' . $sym . "(ptr %obj, ptr %key) {\nentry:\n";
        $out .= "  %pi = ptrtoint ptr %obj to i64\n  %low = icmp ult i64 %pi, 65536\n";
        $out .= "  br i1 %low, label %none, label %go\ngo:\n";
        $out .= $this->emitLoadClassId('%obj');
        $switch = '  switch i64 ' . $this->classIdReg . ", label %none [\n";
        $bodies = '';
        // Each class answers through ONE binary search over its names, sorted the way
        // `strcmp` orders them (a property name is case-sensitive, unlike the function
        // tables). The strcmp chain it replaces ran on every `$o->$name`: a quarter of
        // a Laravel `/api/notes` request went through Carbon's protected names.
        $tables = '';
        foreach ($rows as $cid => $props) {
            $names = \array_map('strval', \array_keys($props));
            \usort($names, static fn(string $a, string $b): int => \strcmp($a, $b));
            $tbl = '@.pdeny.' . $this->mangle($key) . '.' . (string)$cid;
            $cells = [];
            foreach ($names as $p) { $cells[] = '{ ptr, i64 } { ptr ' . $this->litStr($p) . ', i64 ' . $props[$p] . ' }'; }
            $tables .= $tbl . ' = private unnamed_addr constant [' . (string)\count($cells) . ' x { ptr, i64 }] ['
                . \implode(', ', $cells) . "], align 8\n";
            $lbl = $this->ssa->allocLabel('deny.class');
            $hit = $this->ssa->allocLabel('deny.hit');
            $switch .= '    i64 ' . (string)$cid . ', label %' . $lbl . "\n";
            $fr = $this->ssa->allocReg();
            $absent = $this->ssa->allocReg();
            $bodies .= $lbl . ":\n";
            $bodies .= '  ' . $fr . ' = call i64 @__mc_pdeny_find(ptr %key, ptr ' . $tbl . ', i64 ' . (string)\count($cells) . ")\n";
            $bodies .= '  ' . $absent . ' = icmp eq i64 ' . $fr . ", -1\n";
            $bodies .= '  br i1 ' . $absent . ', label %none, label %' . $hit . "\n";
            $bodies .= $hit . ":\n  ret i64 " . $fr . "\n";
        }
        if (!isset($this->propDenyHelpers['@find'])) {
            $this->propDenyHelpers['@find'] = 'emitted';
            $tables .= self::propDenyFindIr();
        }
        $out = $tables . $out . $switch . "  ]\n" . $bodies . "none:\n" . $miss . "}\n\n";
        $this->ssa = $oldSsa;
        $this->classIdReg = $oldClassId;
        $this->propertyReadHelpers[$key] = $out;
    }

    /**
     * Ask {@see propDenyHelper} about `$object->$name`; lastValue = the message word.
     * '' when the scope is unknowable (a rebindable closure, built-in code) or nothing
     * is denied.
     * ponytail: only plain operands, which can be emitted twice; `f()->$n` stays
     * unchecked. Hoist the operands when such a site matters.
     */
    private function dynPropDenyCheck(Node $object, Node $name, string $magic): string
    {
        $scope = $this->accessScope();
        if ($scope === null || $object->kind !== Node::KIND_LOAD_LOCAL
            || ($name->kind !== Node::KIND_LOAD_LOCAL && $name->kind !== Node::KIND_STRING_CONST)) {
            return '';
        }
        $k = $object->type->kind;
        if ($k !== Type::KIND_OBJ && $k !== Type::KIND_CELL && $k !== Type::KIND_UNKNOWN && $k !== Type::KIND_UNION) {
            return '';
        }
        $h = $this->propDenyHelper($scope, $magic);
        if ($h === '') { return ''; }
        $out = $this->emitDynMemberKey($name);
        $keyP = $this->lastValue;
        $out .= $this->emitObjPtrOf($object);
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 ' . $h . '(ptr ' . $this->lastValue . ', ptr ' . $keyP . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** Throw php's Error carrying the message word `$msg` when it is not 0. */
    private function emitDynDeniedThrow(string $msg): string
    {
        $hn = '__pdeny' . \str_replace('%', '', (string)$this->ssa->allocReg());
        $hs = $this->ssa->allocReg();
        $this->locals->slots[$hn] = $hs;
        $out = $this->localVarSlot($hs);
        $out .= '  store i64 ' . $msg . ', ptr ' . $hs . "\n";
        $c = $this->ssa->allocReg();
        $out .= '  ' . $c . ' = icmp ne i64 ' . $msg . ", 0\n";
        $thr = $this->ssa->allocLabel('deny.throw');
        $ok = $this->ssa->allocLabel('deny.ok');
        $out .= '  br i1 ' . $c . ', label %' . $thr . ', label %' . $ok . "\n" . $thr . ":\n";
        $out .= $this->emitNode(new \Compile\Mir\Throw_(
            new \Compile\Mir\NewObj('Error', [
                new \Compile\Mir\LoadLocal($hn, Type::string_()),
                new \Compile\Mir\IntConst(0, Type::int_()),
                new \Compile\Mir\NullConst(Type::obj('Throwable')),
            ], Type::obj('Error')),
            Type::void(),
        ));
        return $out . '  br label %' . $ok . "\n" . $ok . ":\n";
    }

    /** `$o->$name` — a read php refuses from this scope throws; under isset / `??` it is unset. */
    private function emitDynProp(DynProp_ $n): string
    {
        $quiet = $this->dynQuietRead === $n;
        if ($quiet) { $this->dynQuietRead = null; }
        $issetOnly = $quiet && $this->dynIssetOnly === $n;
        if ($issetOnly) { $this->dynIssetOnly = null; }
        $chk = $this->dynPropDenyCheck($n->object, $n->name, $quiet ? '__isset' : '__get');
        if ($chk === '') { return $this->emitDynPropRead($n, $quiet, $issetOnly); }
        $msg = $this->lastValue;
        if (!$quiet) { return $chk . $this->emitDynDeniedThrow($msg) . $this->emitDynPropRead($n); }
        $slot = $this->ssa->allocReg();
        $c = $this->ssa->allocReg();
        $read = $this->ssa->allocLabel('deny.read');
        $end = $this->ssa->allocLabel('deny.end');
        $out = $chk . '  ' . $slot . " = alloca i64\n";
        $out .= '  store i64 ' . (string)\Compile\MemoryAbi::CELL_NULL . ', ptr ' . $slot . "\n";
        $out .= '  ' . $c . ' = icmp ne i64 ' . $msg . ", 0\n";
        $out .= '  br i1 ' . $c . ', label %' . $end . ', label %' . $read . "\n" . $read . ":\n";
        $out .= $this->emitDynPropRead($n, true, $issetOnly) . $this->coerceToI64();
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $end . "\n" . $end . ":\n";
        $v = $this->ssa->allocReg();
        $out .= '  ' . $v . ' = load i64, ptr ' . $slot . "\n";
        $this->lastValue = $v;
        $this->lastValueType = 'i64';
        return $out;
    }

    private function emitDynPropRead(DynProp_ $n, bool $quiet = false, bool $issetOnly = false): string
    {
        // A statically-typed receiver: `$o->$name` reads a DECLARED property when
        // the runtime name matches one (PHP checks declared slots before the
        // dynamic bag). Match the name against each declared property's offset,
        // then fall back to the bag / null.
        $cls = $n->object->type->class ?? '';
        if ($cls !== '' && isset($this->classes[$cls]) && !$this->isRebindableThis($n->object)) {
            $cd = $this->classes[$cls];
            return $this->emitDynPropDispatch($n, $this->declaredPropTypes($cd), $cd, $quiet, $issetOnly);
        }
        // A UNION receiver (`new $cls()` over several classes): gather the declared
        // properties across the atoms; each arm's PropertyAccess_ dispatches on the
        // runtime class_id (emitUnionPropertyAccess).
        if ($n->object->type->kind === Type::KIND_UNION) {
            $props = $this->unionPropTypes($n->object->type);
            if ($props !== []) { return $this->emitDynPropDispatch($n, $props, null, $quiet, $issetOnly); }
        }
        // Classless / erased receiver: match the runtime name against EVERY class's
        // declared properties; each arm's PropertyAccess_ dispatches on the object's
        // class_id, with a stdClass bag fallback for an undeclared name.
        $bagCd = $this->classes['stdClass'] ?? null;
        return $this->emitErasedDynPropDispatch($n, $this->allDeclaredPropTypes(), $bagCd, $n->initCheck && !$quiet);
    }

    /**
     * `$o->$name` for a runtime name NO declared slot of `$o`'s class matches:
     * switch on the object's class_id — a bag class reads its dynamic bag, a class
     * answering through `__get` calls it with the name — and a boxed null for
     * anything else. lastValue ← the boxed cell.
     */
    private function emitDynMissByClassId(string $objPtr, string $keyP, bool $quiet = false, bool $issetOnly = false, bool $check = false): string
    {
        $this->rt->needsTagged = true;
        /** @var array<int, array{0:string,1:ClassDef|string}> $arms */
        $arms = [];
        foreach ($this->bagClassNames() as $name) {
            if (isset($this->classes[$name])) { $arms[$this->classes[$name]->classId] = ['bag', $this->classes[$name]]; }
        }
        foreach ($this->methodHolders('__get') as $cn => $decl) {
            $cd = $this->classes[$cn] ?? null;
            if ($cd === null || $cd->isStruct || isset($this->enums[$cn]) || $this->isClosureClass($cn)) { continue; }
            if (!isset($arms[$cd->classId])) { $arms[$cd->classId] = ['get', $decl, $cn]; }
        }
        $res = $this->ssa->allocReg();
        $out = '  ' . $res . " = alloca i64\n";
        $nullV = $this->ssa->allocReg();
        $out .= '  ' . $nullV . " = call i64 @__manticore_box_null()\n";
        $out .= '  store i64 ' . $nullV . ', ptr ' . $res . "\n";
        if ($arms === []) {
            if ($check) { $out .= $this->emitUndefinedProp($objPtr, '', $keyP); }
            $this->lastValue = $nullV;
            $this->lastValueType = 'i64';
            $this->markCellOpaque($nullV);
            return $out;
        }
        $out .= $this->emitLoadClassId($objPtr);
        $cid = $this->classIdReg;
        $end = $this->ssa->allocLabel('dynmiss.end');
        $miss = $check ? $this->ssa->allocLabel('dynmiss.undef') : $end;
        $sw = '  switch i64 ' . $cid . ', label %' . $miss . " [\n";
        $bodies = '';
        if ($check) {
            $bodies .= $miss . ":\n" . $this->emitUndefinedProp($objPtr, '', $keyP) . '  br label %' . $end . "\n";
        }
        foreach ($arms as $classId => $arm) {
            $lbl = $this->ssa->allocLabel('dynmiss.case');
            $sw .= '    i64 ' . (string)$classId . ', label %' . $lbl . "\n";
            $bodies .= $lbl . ":\n";
            if ($arm[0] === 'bag') {
                $bodies .= $this->emitBagPtrAt($objPtr, $arm[1]->bagOffset());
                $rv = $this->ssa->allocReg();
                $bodies .= '  ' . $rv . ' = call i64 @__mir_bag_get_str(ptr ' . $this->bagPtrReg . ', ptr ' . $keyP . ")\n";
            } else {
                $ni = $this->ssa->allocReg();
                $bodies .= '  ' . $ni . ' = ptrtoint ptr ' . $keyP . " to i64\n";
                // isset() / `??` ask `__isset` first; a class without one is unset.
                $isCls = $quiet ? $this->resolveMethodClass((string)$arm[2], '__isset') : '';
                if ($quiet && $isCls === '') {
                    $rv = $nullV;
                } elseif ($quiet) {
                    $bodies .= $this->emitMagicCall($isCls, '__isset', $objPtr, '', null, $ni);
                    $bodies .= $this->truthinessOf($this->sigs->returnType[$isCls . '____isset'] ?? Type::cell());
                    $yes = $this->ssa->allocReg();
                    $bodies .= '  ' . $yes . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
                    $gl = $this->ssa->allocLabel('dynmiss.get');
                    $nl = $this->ssa->allocLabel('dynmiss.unset');
                    $bodies .= '  br i1 ' . $yes . ', label %' . $gl . ', label %' . $nl . "\n" . $nl . ":\n";
                    $bodies .= '  store i64 ' . $nullV . ', ptr ' . $res . "\n";
                    $bodies .= '  br label %' . $end . "\n" . $gl . ":\n";
                    if ($issetOnly) {
                        // isset() asks only `__isset`; `??` goes on to read the value.
                        $rv = $this->ssa->allocReg();
                        $bodies .= '  ' . $rv . " = call i64 @__manticore_box_bool(i64 1)\n";
                    } else {
                        $bodies .= $this->emitMagicGetCell((string)$arm[1], $objPtr, '', null, $ni);
                        $rv = $this->lastValue;
                    }
                } else {
                    $bodies .= $this->emitMagicGetCell((string)$arm[1], $objPtr, '', null, $ni);
                    $rv = $this->lastValue;
                }
            }
            $bodies .= '  store i64 ' . $rv . ', ptr ' . $res . "\n";
            $bodies .= '  br label %' . $end . "\n";
        }
        $out .= $sw . "  ]\n" . $bodies . $end . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        $this->markCellOpaque($r);
        return $out;
    }
    /**
     * `$o->$name` on an ERASED receiver — the shape that owns the T6 emission
     * peak. The general path builds one arm per property NAME and inlines a full
     * class_id switch inside each, so a single site carries the program's entire
     * property surface: `ClosureExpressionVisitor::getObjectFieldValue` came out
     * at 101 MB of IR, `PDOStatement::makeObject` at 53 MB.
     *
     * Here every arm is a CALL to that property's one shared reader, so a site
     * costs a strcmp and a call per name instead of a class switch per name.
     * The object is evaluated ONCE up front rather than re-emitted per arm,
     * which the general path could not do because only one of its arms runs.
     *
     * @param array<string, Type> $propTypes
     */
    private function emitErasedDynPropDispatch(DynProp_ $n, array $propTypes, ?ClassDef $bagCd, bool $check): string
    {
        $this->rt->needsStrcmp = true;
        $out = $this->emitDynMemberKey($n->name);
        $keyP = $this->lastValue;
        $out .= $this->emitObjPtrOf($n->object);
        $objPtr = $this->lastValue;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $res . "\n";
        $endL = $this->ssa->allocLabel('dynp.end');
        // Every arm calls a per-name reader of ONE signature, so the names are a
        // table: a probe and an indirect call instead of a strcmp chain over the
        // program's whole property surface at every site.
        if (\count($propTypes) >= self::DYNF_TABLE_MIN) {
            $rows = [];
            foreach ($propTypes as $p => $pt) { $rows[(string)$p] = $this->cellPropReadHelperFor((string)$p, false, $check); }
            $out .= $this->dynPropTableProbe($keyP, $rows, 'dynp');
            $fp = $this->lastValue;
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 ' . $fp . '(ptr ' . $objPtr . ")\n";
            $out .= '  store i64 ' . $r . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $this->dynPropMissLabel . ":\n";
            $propTypes = [];
        }
        foreach ($propTypes as $p => $pt) {
            $hitL = $this->ssa->allocLabel('dynp.hit');
            $nextL = $this->ssa->allocLabel('dynp.next');
            $cmp = $this->ssa->allocReg();
            $out .= '  ' . $cmp . ' = call i32 @strcmp(ptr ' . $keyP . ', ptr ' . $this->litStr($p) . ")\n";
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
            $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
            $out .= $hitL . ":\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 ' . $this->cellPropReadHelperFor($p, false, $check) . '(ptr ' . $objPtr . ")\n";
            $out .= '  store i64 ' . $r . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $nextL . ":\n";
        }
        // A name no declared slot matches: judged by the object's REAL class —
        // its dynamic bag, or its `__get` (the receiver is erased, so the stdClass
        // bag offset says nothing about it).
        $out .= $this->emitDynMissByClassId($objPtr, $keyP, false, false, $check);
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $rv = $this->ssa->allocReg();
        $out .= '  ' . $rv . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $rv;
        $this->lastValueType = 'i64';
        // Every arm of the name chain stored a boxed cell (a reader helper, the
        // bag lookup or a boxed null).
        $this->markCellOpaque($rv);
        return $out;
    }

    /** The label a {@see dynPropTableProbe} miss branches to. */
    private string $dynPropMissLabel = '';

    /**
     * Probe the module's `{ name, helper }` table for a runtime member name and
     * branch: a hit continues in the current block with the helper pointer in
     * lastValue, a miss jumps to {@see $dynPropMissLabel}, which the caller
     * opens for its bag / default arm.
     *
     * @param array<string, string> $rows name => helper symbol
     */
    private function dynPropTableProbe(string $keyP, array $rows, string $tag): string
    {
        $this->dynfExtraBodies .= $this->dynfLookupFn();
        $pair = $this->dynfTable($rows);
        $fp = $this->ssa->allocReg();
        $out = '  ' . $fp . ' = call ptr @__mc_dynf_lookup(ptr ' . $keyP . ', ptr '
              . $pair[0] . ', i64 ' . (string)$pair[1] . ")\n";
        $hit = $this->ssa->allocReg();
        $out .= '  ' . $hit . ' = icmp ne ptr ' . $fp . ", null\n";
        $hitL = $this->ssa->allocLabel($tag . '.tab');
        $missL = $this->ssa->allocLabel($tag . '.miss');
        $out .= '  br i1 ' . $hit . ', label %' . $hitL . ', label %' . $missL . "\n";
        $out .= $hitL . ":\n";
        $this->dynPropMissLabel = $missL;
        $this->lastValue = $fp;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * The shared WRITER for `$prop`: `(ptr obj, i64 cell) -> void`, the class_id
     * switch of {@see emitCellStoreProperty} lifted out of the call site.
     *
     * The value's retain stays at the SITE — it is a function of the value NODE
     * and its type, which the helper cannot see. What the helper owns is
     * everything that depends only on the class and the name: each holder's slot
     * store, the `__set` arms, and the bag default.
     */
    private function cellPropertyWriteHelper(string $prop, string $within = '', bool $dropOld = false, bool $dropBoxed = false, bool $hooks = false, bool $ownsCell = false): string
    {
        // $ownsCell: a by-ref write-back handing a count over: a cell slot drops its old value, no hook or guard runs
        // a user-level store ($dropBoxed, or $hooks for one that keeps the old slot value) runs a set hook;
        // unserialize restores the slot itself, as php does, without the hook
        $unser = \str_starts_with($this->frame->name, '__mc_unser_set');
        $hooks = !$unser && ($hooks || $dropBoxed);
        // a user-level store re-initialising a readonly slot is php's Error (not in __clone / unserialize)
        $roGuard = $hooks && !\str_ends_with($this->frame->name, '__clone') && !\str_starts_with($this->frame->name, '__mc_unser_set');
        $key = '__mc_prop_write_' . $this->mangle($prop) . ($roGuard ? '__ro' : '')
             . ($within === '' ? '' : '__in_' . $this->mangle($within))
             . ($dropOld ? '__drop' : '') . ($dropBoxed ? 'b' : '') . ($hooks ? 'h' : '') . ($unser ? 'u' : '') . ($ownsCell ? 'o' : '');
        $sym = '@' . $this->mirHelperSym('manticore_' . $key);
        if (isset($this->propertyReadHelpers[$key])) { return $sym; }

        $fixed = $this->fixedPropertyHolders($prop);
        $hasBag = $this->bagClassNames() !== [];
        // unserialize writes the slot or the bag, never through __set (php's rule)
        $magic = $unser ? [] : $this->magicPropHolders($prop, '__set');
        if ($within !== '') { $this->holdersWithin($within, $fixed, $magic, $hasBag); }

        $oldSsa = $this->ssa;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $oldCellProv = $this->cellProv;
        $oldCellSinkOrd = $this->cellSinkOrd;
        $oldCellSinkFn = $this->cellSinkFnOverride;
        $this->ssa = new SsaBuilder();
        $this->ssa->reset();
        $this->resetCellGuardFrame();
        $this->cellSinkFnOverride = \ltrim($sym, '@');
        $obj = '%obj';
        $cellVal = '%val';
        $out = 'define linkonce_odr void ' . $sym . "(ptr %obj, i64 %val) {\nentry:\n";
        $out .= $this->emitLoadClassId($obj);
        $cid = $this->classIdReg;
        $end = $this->ssa->allocLabel('pw.end');
        $def = $this->ssa->allocLabel('pw.default');
        $switch = '  switch i64 ' . $cid . ', label %' . $def . " [\n";
        $bodies = '';
        $seen = [];
        foreach ($hooks ? $this->hookPropHolders($prop, 'set') : [] as $hc => $hsym) {
            if ($within !== '' && !$this->classIsA($hc, $within)) { continue; }
            $seen[$hc] = true;
            $lbl = $this->ssa->allocLabel('pw.hook');
            $switch .= '    i64 ' . (string)$this->classes[$hc]->classId . ', label %' . $lbl . "\n";
            $bodies .= $lbl . ":\n" . $this->emitCellHookSet($obj, $this->classes[$hc], $prop, $hsym, $cellVal);
            $bodies .= '  br label %' . $end . "\n";
        }
        foreach ($fixed as $cd) {
            if (isset($seen[$cd->name])) { continue; }
            $seen[$cd->name] = true;
            $lbl = $this->ssa->allocLabel('pw.case');
            $switch .= '    i64 ' . (string)$cd->classId . ', label %' . $lbl . "\n";
            $bodies .= $lbl . ":\n";
            if ($roGuard && $this->readonlyDeclClass($cd->name, $prop) !== '') {
                $rg = $this->ssa->allocReg();
                $bodies .= '  ' . $rg . ' = getelementptr inbounds i8, ptr ' . $obj . ', i64 ' . (string)$cd->propertyOffset($prop) . "\n";
                $set = $this->emitInitTest($obj, $cd, $prop, $cd->propertyOffset($prop), $rg, $bodies);
                if ($set !== '') { $bodies .= $this->emitThrowIf($set, 'Error', 'Cannot modify readonly property ' . $this->readonlyDeclClass($cd->name, $prop) . '::$' . $prop); }
            }
            // A by-ref write-back over a slot the erased READ rebuilt (a concrete-
            // element array is cellified into a fresh copy, so the seed never
            // aliased the slot) must give the slot's OLD buffer back: the raw
            // overwrite below would strand it, and every element it holds.
            $bodies .= $this->emitCellSlotStoreDropping($obj, $cd, $prop, $cellVal, $dropOld, $dropBoxed || $ownsCell, $hooks || $ownsCell, !$ownsCell);
            $bodies .= '  br label %' . $end . "\n";
        }
        $magicLbl = '';
        if (\count($magic) >= self::MAGIC_SHARED_MIN && $within === '') {
            // Every holder of `$prop` is a case above, so a class reaching the
            // default arm overloads `__set` exactly when it is one of `$magic`:
            // the module's one predicate stands in for a case per class.
            $magicLbl = $this->ssa->allocLabel('pw.magic');
            $bodies .= $magicLbl . ":\n" . $this->magicDispatchCall('__set', $obj, $prop, $cellVal);
            $bodies .= '  br label %' . $end . "\n";
            $magic = [];
        }
        if (\count($magic) >= self::MAGIC_SHARED_MIN) {
            $lbl = $this->ssa->allocLabel('pw.magic');
            $any = false;
            foreach ($magic as $cname => $_decl) {
                if (isset($seen[$cname])) { continue; }
                $seen[$cname] = true;
                $any = true;
                $switch .= '    i64 ' . (string)$this->classes[$cname]->classId . ', label %' . $lbl . "\n";
            }
            if ($any) {
                $bodies .= $lbl . ":\n" . $this->magicDispatchCall('__set', $obj, $prop, $cellVal);
                $bodies .= '  br label %' . $end . "\n";
            }
            $magic = [];
        }
        foreach ($magic as $cname => $declCls) {
            if (isset($seen[$cname])) { continue; }
            $seen[$cname] = true;
            $lbl = $this->ssa->allocLabel('pw.magic');
            $switch .= '    i64 ' . (string)$this->classes[$cname]->classId . ', label %' . $lbl . "\n";
            $bodies .= $lbl . ":\n";
            $bodies .= $this->emitMagicCall($declCls, '__set', $obj, $prop, $cellVal);
            $bodies .= '  br label %' . $end . "\n";
        }
        $switch .= "  ]\n";
        $out .= $switch . $bodies . $def . ":\n";
        if ($magicLbl !== '') { $out .= $this->magicHolderBranch('__set', $cid, $magicLbl); }
        if ($hasBag && $unser) {
            // unserialize hands every class every NAME the module declares, so a
            // class that does not hold `$prop` lands here. Only an object that
            // HAS a bag takes the key; any other one drops it, as php's per-class
            // fill did. The unguarded bag store takes stdClass's offset for a
            // class without a bag, and would write into one of its own slots.
            $isBag = 'false';
            foreach ($this->classes as $bcd) {
                if (!$bcd->usesBag() && $bcd->name !== 'stdClass') { continue; }
                $eq = $this->ssa->allocReg();
                $out .= '  ' . $eq . ' = icmp eq i64 ' . $cid . ', ' . (string)$bcd->classId . "\n";
                $or = $this->ssa->allocReg();
                $out .= '  ' . $or . ' = or i1 ' . $isBag . ', ' . $eq . "\n";
                $isBag = $or;
            }
            $bagL = $this->ssa->allocLabel('pw.bag');
            $out .= '  br i1 ' . $isBag . ', label %' . $bagL . ', label %' . $end . "\n" . $bagL . ":\n";
            $out .= $this->emitCellBagStoreByName($prop, $obj, $cellVal);
        } elseif ($hasBag) { $out .= $this->emitCellBagStoreByName($prop, $obj, $cellVal); }
        $out .= '  br label %' . $end . "\n";
        $out .= $end . ":\n  ret void\n}\n\n";
        $this->propertyReadHelpers[$key] = $out;

        $this->ssa = $oldSsa;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;
        return $sym;
    }

    /**
     * Narrow a property's holders to the subtypes of `$scls` — the receiver's
     * static class or interface — and answer `$scls`, or '' when nothing was
     * narrowed. Every other holder is an arm that can never fire:
     * `$this->whitespacesConfig = …` under `$this instanceof
     * WhitespacesAwareFixerInterface` carried DOMNode's and SimpleXMLElement's
     * __set arms. A filter that keeps nothing means the name is not one this
     * module can answer for, so the full set stays rather than drop the real class.
     *
     * @param ClassDef[]            $fixed
     * @param array<string, string> $magic
     */
    private function holdersWithin(string $scls, array &$fixed, array &$magic, bool &$hasBag): string
    {
        if ($scls === '') { return ''; }
        $keepFixed = [];
        foreach ($fixed as $cd) {
            if ($this->classIsA($cd->name, $scls)) { $keepFixed[] = $cd; }
        }
        $keepMagic = [];
        foreach ($magic as $cname => $declCls) {
            if ($this->classIsA((string)$cname, $scls)) { $keepMagic[$cname] = $declCls; }
        }
        $keepBag = false;
        foreach ($this->bagClassNames() as $bn) {
            if ($this->classIsA((string)$bn, $scls)) { $keepBag = true; break; }
        }
        if ($keepFixed === [] && $keepMagic === [] && !$keepBag) { return ''; }
        $fixed = $keepFixed;
        $magic = $keepMagic;
        $hasBag = $keepBag;
        return $scls;
    }

    /** The shared reader symbol for `$prop`, built on demand. Unlike the inline
     *  path this asks for one even when a single class declares the name: the
     *  point is that the SITE stays a call, whatever the arm count. */
    private function cellPropReadHelperFor(string $prop, bool $fresh = false, bool $check = false): string
    {
        $enumArms = [];
        if ($prop === 'name' || $prop === 'value') {
            foreach ($this->enums as $ename => $ed) {
                if ($prop === 'value' && $this->edBacking($ed) === '') { continue; }
                $enumArms[$ename] = $ed;
            }
        }
        return $this->cellPropertyReadHelper(
            $prop,
            $this->fixedPropertyHolders($prop),
            $enumArms,
            $this->magicPropHolders($prop, '__get'),
            $this->bagClassNames() !== [],
            $fresh,
            $check,
        );
    }

    /** Declared properties (offset >= 0) of a class as name => Type.
     *  @return array<string, Type> */
    private function declaredPropTypes(ClassDef $cd): array
    {
        $out = [];
        foreach ($cd->propertyNames as $p) {
            if ($cd->propertyOffset($p) < 0) { continue; }
            $out[$p] = $cd->propertyTypes[$p] ?? Type::cell();
        }
        return $out;
    }

    /** Declared properties across a union's atoms, name => Type. Atoms that
     *  disagree on a property's kind collapse it to a cell.
     *  @return array<string, Type> */
    private function unionPropTypes(Type $u): array
    {
        $out = [];
        foreach ($u->atoms as $atom) {
            $cn = $atom->class ?? '';
            if ($cn === '' || !isset($this->classes[$cn])) { continue; }
            foreach ($this->declaredPropTypes($this->classes[$cn]) as $p => $pt) {
                if (!isset($out[$p])) { $out[$p] = $pt; }
                elseif ($out[$p]->kind !== $pt->kind) { $out[$p] = Type::cell(); }
            }
        }
        return $out;
    }

    /** `$o->$name` on a receiver with a known member set (a class or a union):
     *  strcmp the runtime name against each declared property and reuse the full
     *  property-read path (hooks, subclass offsets, float/obj coercion, union
     *  class_id dispatch) for the match, boxing its result to a cell; otherwise
     *  fall back to the dynamic bag ($bagCd) or null. One arm runs, so re-emitting
     *  the object per arm evaluates it once at runtime.
     *  @param array<string, Type> $propTypes */
    private function emitDynPropDispatch(DynProp_ $n, array $propTypes, ?ClassDef $bagCd, bool $quiet = false, bool $issetOnly = false): string
    {
        $this->rt->needsStrcmp = true;
        $out = $this->emitDynMemberKey($n->name);
        $keyP = $this->lastValue;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $res . "\n";
        $check = $n->initCheck && !$quiet;
        $endL = $this->ssa->allocLabel('dynp.end');
        // Inlining the full read path per name made a site cost names × class
        // switch: Carbon::roundUnit reached 348K lines of IR. Past a few names,
        // probe the table of shared per-name readers instead, as the erased path does.
        $tabled = \count($propTypes) >= self::DYNF_TABLE_MIN;
        $staticNames = $propTypes;
        $objPtr = '';
        if ($tabled) {
            $out .= $this->emitObjPtrOf($n->object);
            $objPtr = $this->lastValue;
            $rows = [];
            foreach ($propTypes as $p => $pt) { $rows[(string)$p] = $this->cellPropReadHelperFor((string)$p, false, $check); }
            $out .= $this->dynPropTableProbe($keyP, $rows, 'dynp');
            $fp = $this->lastValue;
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 ' . $fp . '(ptr ' . $objPtr . ")\n";
            $out .= '  store i64 ' . $r . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $this->dynPropMissLabel . ":\n";
            $propTypes = [];
        }
        foreach ($propTypes as $p => $pt) {
            $hitL = $this->ssa->allocLabel('dynp.hit');
            $nextL = $this->ssa->allocLabel('dynp.next');
            $cmp = $this->ssa->allocReg();
            $out .= '  ' . $cmp . ' = call i32 @strcmp(ptr ' . $keyP . ', ptr ' . $this->litStr($p) . ")\n";
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
            $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
            $out .= $hitL . ":\n";
            $pa = new PropertyAccess_($n->object, $p, $pt);
            $pa->initCheck = $check;
            $out .= $this->emitPropertyAccess($pa);
            // A CELL / UNKNOWN receiver's read (emitCellPropertyRead /
            // emitRawPropByClassId) ALREADY yields a boxed cell; a typed or union
            // receiver's read yields the raw slot value that must be boxed here.
            // Boxing an already-boxed cell double-boxes (an int cell re-read raw).
            $rk = $n->object->type->kind;
            if ($rk !== Type::KIND_CELL && $rk !== Type::KIND_UNKNOWN) {
                $out .= $this->boxToCell($pt);
            }
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $nextL . ":\n";
        }
        // A name no declared slot matches reaches `__get` — Carbon's
        // `$this->$name` over `year`/`month`/… is entirely that. The bag read
        // below assumed a bag slot the class need not have.
        $getter = $bagCd !== null ? $this->resolveMethodClass($bagCd->name, '__get') : '';
        if ($getter !== '') {
            // The table probe already evaluated the receiver: reuse it.
            if ($objPtr === '') { $out .= $this->emitObjPtrOf($n->object); $objPtr = $this->lastValue; }
            $ni = $this->ssa->allocReg();
            $out .= '  ' . $ni . ' = ptrtoint ptr ' . $keyP . " to i64\n";
            $out .= $this->emitMagicGetCell($getter, $objPtr, '', null, $ni);
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        } elseif ($bagCd !== null && $bagCd->usesBag()) {
            if ($objPtr === '') { $out .= $this->emitObjPtrOf($n->object); $objPtr = $this->lastValue; }
            $out .= $this->emitBagPtr($n->object, $objPtr, $bagCd->bagOffset());
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call i64 @__mir_bag_get_str(ptr ' . $this->bagPtrReg
                  . ', ptr ' . $keyP . ")\n";
            $out .= '  store i64 ' . $reg . ', ptr ' . $res . "\n";
        } elseif ($bagCd === null || !$bagCd->isFinal) {
            // A union receiver, or a parent-typed one (`obj<Base>` over a list of
            // subclasses), does not name the object's real class: a subclass may
            // answer the miss through its own `__get` or bag. Ask the runtime
            // class instead of leaving the zero the slot was seeded with, which
            // reads back as float(0).
            if ($objPtr === '') { $out .= $this->emitObjPtrOf($n->object); $objPtr = $this->lastValue; }
            // A subclass may declare a name the static class does not; its slot
            // answers before its `__get` or bag does.
            $out .= $this->emitDynSubclassDeclared($n, $objPtr, $keyP, $staticNames, $res, $endL, $quiet);
            $out .= $this->emitDynMissByClassId($objPtr, $keyP, $quiet, $issetOnly, $check);
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        } elseif ($check) {
            if ($objPtr === '') { $out .= $this->emitObjPtrOf($n->object); $objPtr = $this->lastValue; }
            $out .= $this->emitUndefinedProp($objPtr, '', $keyP);
        }
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $loaded = $this->ssa->allocReg();
        $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $loaded;
        $this->lastValueType = 'i64';
        if ($tabled) { $this->markCellOpaque($loaded); }
        return $out;
    }

    /**
     * Names the receiver's possible subclasses declare beyond the static
     * member set. For each, strcmp the runtime key and answer through that
     * name's shared reader (it dispatches on the real class_id); a miss falls
     * through. A hit stores into `$res` and jumps to `$endL`.
     *
     * @param array<string, Type> $staticNames
     */
    private function emitDynSubclassDeclared(DynProp_ $n, string $objPtr, string $keyP, array $staticNames, string $res, string $endL, bool $quiet = false): string
    {
        $roots = [];
        $t = $n->object->type;
        if (($t->class ?? '') !== '' && isset($this->classes[$t->class])) {
            $roots[] = $t->class;
        } elseif ($t->kind === Type::KIND_UNION) {
            foreach ($t->atoms as $atom) {
                $cn = $atom->class ?? '';
                if ($cn !== '' && isset($this->classes[$cn])) { $roots[] = $cn; }
            }
        }
        $extra = [];
        // A name is read through the shared reader only when EVERY class under the
        // receiver that declares it does so as a public, instance slot that is always
        // initialised (untyped or defaulted). Otherwise the reader could disclose a
        // private/protected slot, or return the zero of an uninitialised typed one.
        $unsafe = [];
        $magic = [];
        $bags = $this->bagClassNames();
        foreach ($this->classes as $cn => $cd) {
            if ($cd->isStruct || isset($this->enums[$cn])) { continue; }
            $under = false;
            foreach ($roots as $r) {
                if ($this->classIsA((string)$cn, $r)) { $under = true; break; }
            }
            if (!$under) { continue; }
            if ($quiet && ($this->resolveMethodClass((string)$cn, '__isset') !== ''
                || $this->resolveMethodClass((string)$cn, '__get') !== ''
                || \in_array($cn, $bags, true))) {
                $magic[(string)$cn] = $cd;
            }
            foreach ($this->declaredPropTypes($cd) as $p => $_) {
                $pm = $cd->propertyMeta[$p] ?? null;
                if ($pm === null || $cd->isShadowSlot($p) || $pm->isStatic || $pm->visibility !== 'public'
                    || ($pm->typeHint !== '' && !$pm->hasDefault)) {
                    $unsafe[(string)$p] = true;
                    continue;
                }
                if (isset($staticNames[$p])) { continue; }
                $extra[(string)$p] = true;
            }
        }
        foreach ($unsafe as $p => $_) { unset($extra[$p]); }
        // A quiet read answers a declared slot before `__isset`/`__get`, but the shared
        // reader would run `__get` for a class that lacks the slot, skipping its
        // `__isset`. So a name is read as a slot only when every overloading class
        // under the receiver declares it too; otherwise it keeps the magic path.
        foreach ($magic as $cd) {
            $decl = $this->declaredPropTypes($cd);
            foreach ($extra as $p => $_) {
                if (!isset($decl[$p])) { unset($extra[$p]); }
            }
        }
        if ($extra === []) { return ''; }
        $out = '';
        if (\count($extra) >= self::DYNF_TABLE_MIN) {
            $rows = [];
            foreach ($extra as $p => $_) { $rows[$p] = $this->cellPropReadHelperFor($p); }
            $out .= $this->dynPropTableProbe($keyP, $rows, 'dynx');
            $fp = $this->lastValue;
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 ' . $fp . '(ptr ' . $objPtr . ")\n";
            $out .= '  store i64 ' . $r . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            return $out . $this->dynPropMissLabel . ":\n";
        }
        foreach ($extra as $p => $_) {
            $hitL = $this->ssa->allocLabel('dynx.hit');
            $nextL = $this->ssa->allocLabel('dynx.next');
            $cmp = $this->ssa->allocReg();
            $out .= '  ' . $cmp . ' = call i32 @strcmp(ptr ' . $keyP . ', ptr ' . $this->litStr($p) . ")\n";
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
            $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n" . $hitL . ":\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 ' . $this->cellPropReadHelperFor($p, false, $n->initCheck && !$quiet) . '(ptr ' . $objPtr . ")\n";
            $out .= '  store i64 ' . $r . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n" . $nextL . ":\n";
        }
        return $out;
    }

    /** `$o->$m(args)` on a known-class receiver: strcmp the runtime name against
     *  each method the class declares/inherits and reuse the full method-call
     *  path for the match (arg boxing, virtual dispatch, LSB), boxing the result
     *  to a cell; an undeclared name falls back to __call, else null. One arm
     *  runs, so re-emitting receiver/args per arm evaluates each once. */
    /** Method names dispatchable on a receiver type — a single class (self +
     *  ancestors) or a union (across the atoms) — as name => return Type.
     *  Atoms disagreeing on a method's return kind collapse it to a cell.
     *  Null when the receiver has no static class set (cell / unknown). */
    /**
     * @return array<string, Type>|null
     */
    private function dynMethodCandidates(Type $t, int $argc): ?array
    {
        $roots = [];
        $single = $t->class ?? '';
        if ($single !== '' && isset($this->classes[$single])) {
            $roots = [$single];
        } elseif ($t->kind === Type::KIND_UNION) {
            foreach ($t->atoms as $atom) {
                $cn = $atom->class ?? '';
                if ($cn !== '' && isset($this->classes[$cn])) { $roots[] = $cn; }
            }
        }
        if ($roots === []) { return $this->classlessMethodCandidates($argc); }
        $out = [];
        foreach ($roots as $root) {
            $c = $root;
            while ($c !== '' && isset($this->classes[$c])) {
                foreach ($this->classes[$c]->methodNames as $m => $_) {
                    if ($m === '__construct' || $m === '__call') { continue; }
                    $holder = $this->resolveMethodClass($root, $m);
                    if ($holder === '') { continue; }
                    if (!$this->methodTakesArgc($holder, $m, $argc)) { continue; }
                    $rt = $this->sigs->returnType[$holder . '__' . $m] ?? Type::cell();
                    if (!isset($out[$m])) { $out[$m] = $rt; }
                    elseif ($out[$m]->kind !== $rt->kind) { $out[$m] = Type::cell(); }
                }
                $c = $this->classes[$c]->parent;
            }
        }
        return $out;
    }

    /**
     * Site-local semantic safety classifier for the shared spread helper. If a
     * candidate name has even one possible by-ref/variadic implementation, the
     * erased receiver cannot route that name through `...$a` safely; keep the
     * entire site on the original inline dispatcher instead.
     * A private / protected method counts only when the site's own scope can
     * reach it ({@see DynProp_::$scope}); from anywhere else the shared helper
     * refuses it as php does, so a program full of non-public methods of
     * unrelated classes no longer sends every one of those names inline.
     * @param array<string, Type> $methods
     * @return array<string, true>
     */
    private function dynamicMethodUnsupportedNames(array $methods, string $scope): array
    {
        $out = [];
        foreach ($methods as $mn => $_) {
            foreach ($this->classes as $cd) {
                if (!isset($cd->methodNames[$mn])) { continue; }
                if (!isset($cd->methodMeta[$mn])) {
                    $out[$mn] = true;
                    break;
                }
                $mm = $this->asMethodMeta($cd->methodMeta[$mn]);
                if ($mm->visibility !== 'public') {
                    if ($scope === \Compile\Mir\DynProp_::ANY_SCOPE
                        || ($scope !== '' && ($cd->name === $scope
                            || $this->classIsA($cd->name, $scope) || $this->classIsA($scope, $cd->name)))) {
                        $out[$mn] = true;
                        break;
                    }
                    continue;
                }
                foreach ($mm->params as $pm) {
                    $p = $this->asParamMeta($pm);
                    if ($p->byRef || $p->variadic) {
                        $out[$mn] = true;
                        break 2;
                    }
                }
            }
        }
        return $out;
    }

    /** Methods dispatchable on a CLASSLESS (cell / unknown) receiver: every
     *  method across all classes, as name => return Type. Implementers that
     *  disagree on the return kind collapse to a cell — the emit-side dispatch
     *  boxes each arm's return by its own type (emitMethodCall's per-arm boxing
     *  when the result is cell), so the merged value is a uniform cell. */
    /**
     * @return array<string, Type>
     */
    private function classlessMethodCandidates(int $argc): array
    {
        // Every erased dynamic call site asked this — classes x methods walks
        // per site — and the answer depends on the argument count alone.
        if (isset($this->classlessCandidatesMemo[$argc])) { return $this->classlessCandidatesMemo[$argc]; }
        $out = [];
        foreach ($this->classes as $cd) {
            foreach ($cd->methodNames as $m => $_) {
                if ($m === '__construct' || $m === '__call') { continue; }
                $holder = $this->resolveMethodClass($cd->name, $m);
                if ($holder === '') { continue; }
                if (!$this->methodTakesArgc($holder, $m, $argc)) { continue; }
                $rt = $this->sigs->returnType[$holder . '__' . $m] ?? Type::cell();
                if (!isset($out[$m])) { $out[$m] = $rt; }
                elseif ($out[$m]->kind !== $rt->kind) { $out[$m] = Type::cell(); }
            }
        }
        $this->classlessCandidatesMemo[$argc] = $out;
        return $out;
    }

    /**
     * Can `$holder::$m` be called with exactly `$argc` arguments?
     *
     * A dynamic name is dispatched by an inline `strcmp` chain, one arm per
     * candidate NAME, and on an erased receiver the candidate set is every
     * method of every class — 312 arms and 272 KB of IR for `prelude/ob.php`'s
     * 15-line `__mc_ob_call`, in a module with 99 classes. Arity is the one
     * thing the call site knows for certain about the target, and it cuts that
     * set hard: an ob handler is invoked with two arguments, so no zero-arg
     * accessor can ever be what `$o->$m($buf, $phase)` reaches.
     *
     * ⚠ This is a real semantic edge, not only a size fix. php throws
     * ArgumentCountError when a method is called with too few arguments; the
     * dispatch's default arm answers null. Dropping the arm moves the wrong
     * answer from one shape to the other and neither matches Zend — the fix for
     * that is a throw in the default arm, which is a separate change.
     *
     * Fails OPEN: a method with no recorded meta (an interface method, an
     * imported class) keeps its arm — and so does an argc of -1, the call site
     * saying it does not know ({@see siteArgc}).
     */
    /**
     * Does ANY class that could answer one of these dynamic method names declare
     * a BY-REF parameter for it? A by-ref argument needs the inline path's
     * address discipline, which a value parameter cannot carry, so one such
     * candidate anywhere vetoes the shared-helper extraction for the whole site.
     *
     * Conservative on purpose: a false positive only keeps today's inline path.
     *
     * @param array<string, Type> $methods candidate method names => return type
     */
    private function dynMethodNameHasRefParam(string $method, int $argc): bool
    {
        $memo = $method . '/' . (string)$argc;
        if (isset($this->dynRefParamMemo[$memo])) { return $this->dynRefParamMemo[$memo]; }
        $hit = $this->dynMethodHasRefParam([$method => true], $argc);
        $this->dynRefParamMemo[$memo] = $hit;
        return $hit;
    }

    /** @var array<string, bool> name/argc => does any candidate take a by-ref param */
    private array $dynRefParamMemo = [];

    /** @var array<string, string> inline-fallback shape key => helper symbol, or "" when not served */
    private array $dynInlSyms = [];

    private function dynMethodHasRefParam(array $methods, int $argc): bool
    {
        foreach ($methods as $m => $_ignored) {
            foreach ($this->methodHolders((string)$m) as $cn => $decl) {
                if (!$this->methodTakesArgc($decl, (string)$m, $argc)) { continue; }
                $sym = $this->lsbTarget($decl, (string)$m, $cn);
                // ⚠ `anyRefParam`, NOT `refParams[$sym] !== []`. That field is a
                // per-parameter BOOL ARRAY, so an ordinary one-argument method
                // has `[false]` — non-empty — and the veto fired on every
                // candidate, silently keeping the inline path. The predicate has
                // an owner; asking it is the whole point.
                if ($this->anyRefParam($sym)
                    || ($this->sigs->returnsByRef[$sym] ?? false)) {
                    // ⚠ A conservative gate fails SILENTLY — name the veto.
                    if (\getenv('MANTICORE_DYNM_TRACE') !== false) {
                        \error_log('DYNM veto: ' . $cn . '::' . (string)$m . ' by-ref');
                    }
                    return true;
                }
            }
        }
        return false;
    }

    private function methodTakesArgc(string $holder, string $m, int $argc): bool
    {
        if ($argc < 0) { return true; }
        $hd = $this->classes[$holder] ?? null;
        if ($hd === null) { return true; }
        if (!isset($hd->methodMeta[$m])) { return true; }
        $mm = $this->asMethodMeta($hd->methodMeta[$m]);
        $total = 0;
        foreach ($mm->params as $pm) {
            $p = $this->asParamMeta($pm);
            if ($p->variadic) { return $argc >= $mm->requiredParams(); }
            $total = $total + 1;
        }
        return $argc >= $mm->requiredParams() && $argc <= $total;
    }

    /**
     * How many arguments a call site passes, or -1 when it cannot be known
     * statically. A `...$arr` argument is ONE node carrying a RUN-TIME number of
     * values, so counting nodes answers a different question than the arity
     * filter asks — `$o->$m(...$args)` counted as one argument and every 0-arg
     * and 2+-arg candidate lost its arm, leaving the default to answer null in
     * silence (`__mc_call_shutdown`, so a `[$obj,'close']` shutdown callback
     * simply never ran).
     *
     * @param Node[] $args
     */
    private function siteArgc(array $args): int
    {
        foreach ($args as $a) {
            if ($a->kind === Node::KIND_SPREAD) { return -1; }
        }
        return \count($args);
    }

    /** Read a MethodMeta through a TYPED local: a field read off an untyped
     *  slot resolves the wrong offset under the self-host. */
    private function asMethodMeta(\Compile\Mir\MethodMeta $mm): \Compile\Mir\MethodMeta
    {
        return $mm;
    }

    /** {@see asMethodMeta} — same reason. */
    private function asParamMeta(\Compile\Mir\ParamMeta $p): \Compile\Mir\ParamMeta
    {
        return $p;
    }

    /** Only use the uniform dynamic ABI when every closed-world target has a
     * synthesized fixed-arity trampoline. Missing metadata fails closed to the
     * existing inline dispatcher. */
    private function asSpreadNode(Node $node): \Compile\Mir\Spread_
    {
        return $node;
    }

    private function asTernary(Node $node): \Compile\Mir\Ternary
    {
        return $node;
    }

    private function dynamicMethodTrampolinesEligible(Type $receiver, array $methods): bool
    {
        $reachable = [];
        $root = $receiver->class ?? '';
        if ($root !== '' && isset($this->classes[$root])) {
            foreach ($this->selfAndDescendants($root) as $name) { $reachable[$name] = true; }
        } elseif ($receiver->kind === Type::KIND_UNION) {
            foreach ($receiver->atoms as $atom) {
                $name = $atom->class ?? '';
                if ($name === '' || !isset($this->classes[$name])) { continue; }
                foreach ($this->selfAndDescendants($name) as $desc) { $reachable[$desc] = true; }
            }
        } else {
            foreach ($this->classes as $cd) { $reachable[$cd->name] = true; }
        }
        // A statically known receiver with `__call` needs a different argument
        // pack (`name`, then the original args array), so retain the inline path
        // there. An erased receiver already uses the open fallback for unknown
        // names; normal methods can still use this table without changing that
        // existing behavior.
        if ($root !== '' || $receiver->kind === Type::KIND_UNION) {
            foreach ($reachable as $name => $_) {
                if ($this->resolveMethodClass($name, '__call') !== '') { return false; }
            }
        }
        foreach ($reachable as $name => $_) {
            $cd = $this->classes[$name] ?? null;
            if ($cd === null) { continue; }
            foreach ($methods as $method => $_) {
                $holder = $this->resolveMethodClass($cd->name, $method);
                if ($holder === '') { continue; }
                $mm = $this->classes[$holder]->methodMeta[$method] ?? null;
                if ($mm === null || !\Compile\Mir\Passes\TrampolineSynth::invokable($mm)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * The runtime NAME of a dynamic member (`$o->$m`, `$o->$m()`, `$o->$m = v`)
     * as a `ptr` fit for strcmp. lastValue ← ptr.
     *
     * A name read out of an erased slot — `$cb = [$obj, "hi"]; $m = $cb[1];` —
     * is a NaN-boxed CELL, and coerceToPtr is a bare inttoptr: strcmp then
     * dereferenced the tag bits and the program segfaulted. Mask the payload out
     * whenever the static type is not already a concrete string. Masking is
     * identity for a raw heap pointer (user-space VAs fit in the payload bits),
     * so the erased/unknown case is safe from both directions.
     */
    private function emitDynMemberKey(Node $name): string
    {
        // A property name is a string: `$o->{0}` asks for "0". A cell may hold anything scalar.
        $k = $name->type->kind;
        if ($k === Type::KIND_INT || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL) {
            return $this->emitNode(new \Compile\Mir\Cast('string', $name, Type::string_()));
        }
        $out = $this->emitNode($name);
        if ($k === Type::KIND_CELL) {
            $out .= $this->coerceToI64();
            return $out . $this->coerceCellToStr($this->lastValue);
        }
        $out .= $k === Type::KIND_STRING
            ? $this->coerceToPtr() : $this->cellToPtr();
        return $out;
    }

    /**
     * Emit one reusable zero-argument dynamic-method helper for an erased
     * receiver. The old dynamic-name arm re-emitted the full class-id method
     * dispatch inside the caller for every possible method name, so a small
     * accessor routine could become a 100+ MB function. The helper keeps the
     * receiver ABI erased (one i64), performs the ordinary fixed-name dispatch
     * once, and returns the already boxed cell result.
     *
     * Extended to a FIXED argument count. The zero-arg restriction was stated as
     * "no by-ref/spread/default argument contracts to preserve", and those are
     * now gated at the call site instead of assumed away: no spread among the
     * site's args, and no candidate method with a by-ref parameter
     * (`$this->sigs->refParams`). Everything else the arguments need is already
     * register-based — {@see vdArmArgs} boxes/unboxes cell↔non-cell, pads the
     * arity and handles the spread tail from a LIST STRING and two type arrays,
     * never from nodes — so the args ride in as extra `i64` parameters.
     *
     * That restriction was not academic: `prelude/errors.php`'s
     * `__mc_call_exception_handler` is `$o->$m($e)`, one argument, and it emitted
     * **1 876 MB** on the T6 tier — the single costliest function of the run,
     * with the next one at 78 MB. It is a prelude function, so every program
     * paid for it.
     *
     * The receiver must still be a CELL/UNKNOWN/UNION local: that read has no
     * evaluation side effects. Typed receivers keep the inline path.
     *
     * @param Type[] $argTypes the SITE's argument types, positionally
     */
    private function dynamicMethodZeroArgHelper(string $method, Type $retT, int $line, array $argTypes = []): string
    {
        $key = $method . '|' . $retT->kind . '|' . ($retT->class ?? '');
        // The arg types are part of the KEY: two sites calling the same method
        // name with differently-typed arguments need different coercion, and a
        // helper that ignored that would silently serve one shape to the other.
        foreach ($argTypes as $at) {
            $key .= '|a' . $at->kind . ':' . ($at->class ?? '');
        }
        $argc = \count($argTypes);
        $name = '__mc_dyn_method' . (string)$argc . '_' . $this->mangle(\str_replace(['|', ':'], '_', $key));
        $sym = '@manticore_' . $name;
        if (isset($this->dynamicMethodHelpers[$key])) { return $sym; }

        $oldSsa = $this->ssa;
        $oldLocals = $this->locals;
        $oldCf = $this->cf;
        $oldArena = $this->arena;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $oldRawRef = $this->rawRefCall;
        $oldSpread = $this->spreadTail;
        $oldPad = $this->lastPadArgs;
        $oldVdResult = $this->vdResult;
        $oldVdArm = $this->vdArmList;
        $oldVdArgc = $this->vdSiteArgc;
        $oldNeedsBacktrace = $this->rt->needsBacktrace;
        $oldCellProv = $this->cellProv;
        $oldCellSinkOrd = $this->cellSinkOrd;
        $oldCellSinkFn = $this->cellSinkFnOverride;

        $this->ssa = new SsaBuilder();
        $this->ssa->reset();
        $this->resetCellGuardFrame();
        $this->cellSinkFnOverride = \ltrim($sym, '@');
        $this->locals = new LocalSlots();
        $this->cf = new ControlFlow();
        $this->arena = new ArenaContext();
        $this->rawRefCall = false;
        $this->spreadTail = null;
        $this->lastPadArgs = '';
        $this->vdResult = '';
        $this->vdArmList = '';
        $this->vdSiteArgc = 0;

        $slot = $this->ssa->allocReg();
        $this->locals->slots['__mc_dyn_obj'] = $slot;
        $params = 'i64 %obj';
        $argList = '';
        /** @var Type[] $argOutTypes index 0 is the implicit $this */
        $argOutTypes = [];
        if ($argc > 0) {
            $argOutTypes[] = $retT;   // slot 0 is never read by vdArmArgs
            $i = 0;
            while ($i < $argc) {
                $params .= ', i64 %a' . (string)$i;
                $argList .= ', i64 %a' . (string)$i;
                $argOutTypes[] = $argTypes[$i];
                $i = $i + 1;
            }
        }
        // linkonce_odr for the same reason as __mir_dyninl_*: one copy per module, not one per part.
        $body = 'define linkonce_odr i64 ' . $sym . '(' . $params . ") {\nentry:\n";
        $body .= '  ' . $slot . " = alloca i64\n";
        $body .= '  store i64 %obj, ptr ' . $slot . "\n";
        $objLoad = $this->ssa->allocReg();
        $body .= '  ' . $objLoad . ' = load i64, ptr ' . $slot . "\n";
        $objArg = $this->ssa->allocReg();
        $body .= '  ' . $objArg . ' = and i64 ' . $objLoad . ", 281474976710655\n";

        // Build the same closed-world target set as emitMethodCall's erased
        // receiver path, but call emitVirtualDispatch directly. Going through a
        // synthetic MethodCall would recursively re-enter the full method-call
        // lowering machinery while the helper itself is being emitted.
        $cands = [];
        $targets = [];
        $erasedSyms = [];
        $distinct = [];
        /** @var array<string, bool> $seenTargets */
        $seenTargets = [];
        $fallback = '';
        foreach ($this->methodHolders($method) as $cn => $decl) {
            $cd = $this->classes[$cn];
            if (!$this->methodTakesArgc($decl, $method, $argc)) { continue; }
            if ($fallback === '') { $fallback = $decl; }
            $fullPre = $this->lsbTarget($decl, $method, $cd->name);
            $full = $this->erasedEntry($cd->name, '', $method, $fullPre);
            if ($full !== $fullPre) { $erasedSyms[$full] = true; }
            if (!$this->hasEmittedFunction($full)) { continue; }
            $cands[] = $cd->name;
            $targets[$cd->name] = $full;
            if (!isset($seenTargets[$full])) { $seenTargets[$full] = true; $distinct[] = $full; }
        }
        if ($fallback === '' || $distinct === []) {
            $body .= "  ret i64 0\n}\n\n";
            $this->dynamicMethodHelpers[$key] = $body;
            $this->ssa = $oldSsa;
            $this->locals = $oldLocals;
            $this->cf = $oldCf;
            $this->arena = $oldArena;
            $this->lastValue = $oldLast;
            $this->lastValueType = $oldLastType;
            $this->classIdReg = $oldClassId;
            $this->rawRefCall = $oldRawRef;
            $this->spreadTail = $oldSpread;
            $this->lastPadArgs = $oldPad;
            $this->vdResult = $oldVdResult;
            $this->vdArmList = $oldVdArm;
            $this->vdSiteArgc = $oldVdArgc;
            $this->rt->needsBacktrace = $oldNeedsBacktrace;
            $this->cellProv = $oldCellProv;
            $this->cellSinkOrd = $oldCellSinkOrd;
            $this->cellSinkFnOverride = $oldCellSinkFn;
            return $sym;
        }
        $fallbackFull = $this->lsbTarget($fallback, $method, '');
        if (!$this->hasEmittedFunction($fallbackFull)) { $fallbackFull = $distinct[0]; }
        $faCands = $distinct;
        $faCands[] = $fallbackFull;
        $this->vdSiteArgc = 1 + $argc;
        $body .= $this->faPushAny($faCands, -1, [], 1 + $argc);
        if ($this->rt->needsBacktrace) { $body .= $this->btPush($method, $line); }
        $boxCell = $retT->kind === Type::KIND_CELL;
        $body .= $this->emitVirtualDispatch(
            $objArg,
            'i64 ' . $objArg . $argList,
            $cands,
            $targets,
            $fallbackFull,
            $method,
            $boxCell,
            $erasedSyms,
            $argOutTypes,
        );
        $result = $this->vdResult;
        if (!$boxCell) {
            $this->lastValue = $result;
            $this->lastValueType = 'i64';
            $body .= $this->boxToCell($retT);
            $result = $this->lastValue;
        }
        if ($this->rt->needsBacktrace) { $body .= $this->btPop(); }
        $body .= '  ret i64 ' . $result . "\n}\n\n";
        $this->dynamicMethodHelpers[$key] = $body;

        $this->ssa = $oldSsa;
        $this->locals = $oldLocals;
        $this->cf = $oldCf;
        $this->arena = $oldArena;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        $this->rawRefCall = $oldRawRef;
        $this->spreadTail = $oldSpread;
        $this->lastPadArgs = $oldPad;
        $this->vdResult = $oldVdResult;
        $this->vdArmList = $oldVdArm;
        $this->vdSiteArgc = $oldVdArgc;
        $this->rt->needsBacktrace = $oldNeedsBacktrace;
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;
        return $sym;
    }

    /**
     * The inline-only fallback of a table dispatch ({@see emitDynMethodDispatch})
     * as ONE helper per shape, `i64 (i64 recv, ptr name, ptr args)`. On that
     * path every arm reads its arguments out of the packed array, so the body
     * depends only on the receiver's static type, the scope, the name set and
     * the argument shape — and every site agreeing on those spliced the same
     * chain: one arm per method of every table-less class (the prelude's
     * Reflection, Intl, PDO, Ds…), 1 381 arms in each `__call` forwarder
     * symfony has. '' when the shape is not served (a union with a non-object
     * atom); the caller keeps the inline chain.
     *
     * @param array<string, Type> $methods
     */
    private function dynamicMethodSpreadFallbackHelper(\Compile\Mir\DynProp_ $dp, array $methods, int $fixedN, Type $resT): string
    {
        $rt = $dp->object->type;
        $rk = $rt->kind;
        if ($rk !== Type::KIND_CELL && $rk !== Type::KIND_UNKNOWN && $rk !== Type::KIND_OBJ
            && $rk !== Type::KIND_UNION) { return ''; }
        $recvKey = $rt->class ?? '';
        // An object union spells its atoms: symfony's RedisTrait::pipeline()
        // calls `$redis->{$command}(...$args)` on `\Redis|\RedisCluster|…` at
        // four sites, each splicing ~1 000 arms.
        if ($rk === Type::KIND_UNION) {
            foreach ($rt->atoms as $at) {
                if ($at->kind !== Type::KIND_OBJ || ($at->class ?? '') === '') { return ''; }
                $recvKey .= $at->class . '|';
            }
        }
        // No scope in the key: the scope already chose the name set, and the
        // arms themselves never consult it ({@see emitDynMethodInlineFallback}).
        $key = 'inl|' . $rk . ':' . $recvKey . '|' . (string)$fixedN . '|' . $resT->kind;
        foreach ($methods as $m => $mt) { $key .= '|' . (string)$m . ':' . $mt->kind . ':' . ($mt->class ?? ''); }
        if (isset($this->dynInlSyms[$key])) { return $this->dynInlSyms[$key]; }
        $sym = '@' . $this->mirHelperSym($this->keyedHelperName('__mir_dyninl_', $key));
        $this->dynInlSyms[$key] = $sym;

        $oldSsa = $this->ssa;
        $oldLocals = $this->locals;
        $oldCf = $this->cf;
        $oldArena = $this->arena;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $oldRawRef = $this->rawRefCall;
        $oldSpread = $this->spreadTail;
        $oldPad = $this->lastPadArgs;
        $oldVdResult = $this->vdResult;
        $oldVdArm = $this->vdArmList;
        $oldVdArgc = $this->vdSiteArgc;
        $oldAbiDisabled = $this->dynamicMethodAbiDisabled;
        $oldNeedsBacktrace = $this->rt->needsBacktrace;
        $oldCellSinkOrd = $this->cellSinkOrd;
        $oldCellSinkFn = $this->cellSinkFnOverride;
        $oldCellProv = $this->cellProv;

        $this->ssa = new SsaBuilder();
        $this->ssa->reset();
        $this->resetCellGuardFrame();
        $this->cellSinkFnOverride = \ltrim($sym, '@');
        $this->locals = new LocalSlots();
        $this->cf = new ControlFlow();
        $this->arena = new ArenaContext();
        $this->rawRefCall = false;
        $this->spreadTail = null;
        $this->lastPadArgs = '';
        $this->vdResult = '';
        $this->vdArmList = '';
        $this->vdSiteArgc = 0;
        $this->dynamicMethodAbiDisabled = true;

        $objSlot = $this->ssa->allocReg();
        $nameSlot = $this->ssa->allocReg();
        $argsSlot = $this->ssa->allocReg();
        $this->locals->slots['__mc_dyn_obj'] = $objSlot;
        $this->locals->slots['__mc_dyn_name'] = $nameSlot;
        $this->locals->slots['__mc_dyn_args'] = $argsSlot;
        $body = 'define hidden i64 ' . $sym . "(i64 %obj, ptr %name, ptr %args) {\nentry:\n";
        $body .= '  ' . $objSlot . " = alloca i64\n  store i64 %obj, ptr " . $objSlot . "\n";
        $body .= '  ' . $nameSlot . " = alloca i64\n";
        $body .= "  %nameI = ptrtoint ptr %name to i64\n  store i64 %nameI, ptr " . $nameSlot . "\n";
        $body .= '  ' . $argsSlot . " = alloca i64\n";
        $body .= "  %argsI = ptrtoint ptr %args to i64\n  store i64 %argsI, ptr " . $argsSlot . "\n";

        $recv = new \Compile\Mir\LoadLocal('__mc_dyn_obj', $rt);
        $name = new \Compile\Mir\LoadLocal('__mc_dyn_name', Type::string_());
        $hdp = new \Compile\Mir\DynProp_($recv, $name, $dp->type);
        $hdp->scope = $dp->scope;
        $hdp->line = $dp->line;
        $iv = new \Compile\Mir\Invoke_($hdp, $this->dynSpreadArmArgs($fixedN), $resT);
        // Call the old inline implementation directly. Re-entering
        // emitDynMethodCall here would re-run candidate inference against the
        // synthetic nodes and can observe the helper's temporary LocalSlots as
        // if they were a real source call.
        $body .= $this->emitDynMethodInlineFallback($hdp, $iv, $methods, $fixedN);
        $body .= $this->coerceToI64();
        $result = $this->lastValue;
        $body .= '  ret i64 ' . $result . "\n}\n\n";
        if ($this->irIsClosed($body)) {
            $this->dynamicMethodHelpers[$key] = $body;
        } else {
            $this->dynInlSyms[$key] = '';
        }

        $this->ssa = $oldSsa;
        $this->locals = $oldLocals;
        $this->cf = $oldCf;
        $this->arena = $oldArena;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        $this->rawRefCall = $oldRawRef;
        $this->spreadTail = $oldSpread;
        $this->lastPadArgs = $oldPad;
        $this->vdResult = $oldVdResult;
        $this->vdArmList = $oldVdArm;
        $this->vdSiteArgc = $oldVdArgc;
        $this->dynamicMethodAbiDisabled = $oldAbiDisabled;
        $this->rt->needsBacktrace = $oldNeedsBacktrace;
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;
        return $this->dynInlSyms[$key];
    }

    /** @return Node[] the arm's arguments, read out of the packed `__mc_dyn_args` local */
    private function dynSpreadArmArgs(int $fixedN, ?Type $packT = null): array
    {
        $vecT = Type::vec(Type::cell());
        $armArgs = [];
        if ($fixedN < 0) {
            $armArgs[] = new \Compile\Mir\Spread_(new \Compile\Mir\LoadLocal('__mc_dyn_args', $packT ?? $vecT), Type::cell());
        } else {
            for ($i = 0; $i < $fixedN; $i++) {
                $armArgs[] = new \Compile\Mir\ArrayAccess_(new \Compile\Mir\LoadLocal('__mc_dyn_args', $vecT),
                    new \Compile\Mir\IntConst($i, Type::int_()), Type::cell());
            }
        }
        return $armArgs;
    }

    /** Set while an arm helper body is emitted: its own spread call must stay inline. */
    private bool $noSpreadRoute = false;

    /** @var array<string, string> per-(name, receiver, arity) arm helper key => symbol, '' when not served */
    private array $dynArmSyms = [];

    /**
     * One arm of {@see dynamicMethodSpreadFallbackHelper} as its own helper
     * `i64 (i64 recv, ptr args)`: the virtual dispatch and argument unpack for
     * ONE method name do not depend on the other names in the shape, so every
     * shape helper that mentions the name shares this body instead of
     * splicing a copy (~210 IR lines per arm, 1 850 arms per shape, 39 shapes).
     * '' when the body is not closed; the caller then inlines the arm.
     */
    private function dynamicMethodSpreadArmHelper(Type $rt, int $fixedN, string $m, Type $retT, int $srcArgc = -1, ?Type $packT = null): string
    {
        $recvKey = $rt->class ?? '';
        if ($rt->kind === Type::KIND_UNION) {
            foreach ($rt->atoms as $at) { $recvKey .= ($at->class ?? '') . '|'; }
        }
        $key = 'inlarm|' . $rt->kind . ':' . $recvKey . '|' . (string)$fixedN . '|' . $retT->kind . ':' . ($retT->class ?? '') . '|' . $m . '|' . (string)$srcArgc
            . ($packT === null ? '' : '|' . $packT->exactString());
        if (isset($this->dynArmSyms[$key])) { return $this->dynArmSyms[$key]; }
        $sym = '@' . $this->mirHelperSym($this->keyedHelperName('__mir_dynarm_', $key));
        $this->dynArmSyms[$key] = $sym;

        $oldSsa = $this->ssa;
        $oldLocals = $this->locals;
        $oldCf = $this->cf;
        $oldArena = $this->arena;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $oldRawRef = $this->rawRefCall;
        $oldSpread = $this->spreadTail;
        $oldPad = $this->lastPadArgs;
        $oldVdResult = $this->vdResult;
        $oldVdArm = $this->vdArmList;
        $oldVdArgc = $this->vdSiteArgc;
        $oldAbiDisabled = $this->dynamicMethodAbiDisabled;
        $oldNoSpreadRoute = $this->noSpreadRoute;
        $oldNeedsBacktrace = $this->rt->needsBacktrace;
        $oldCellSinkOrd = $this->cellSinkOrd;
        $oldCellSinkFn = $this->cellSinkFnOverride;
        $oldCellProv = $this->cellProv;
        $oldBtLine = $this->btLineOverride;
        $oldBtFile = $this->btFileOverride;
        $oldBtSsa = $this->btLineOverrideSsa;

        $this->ssa = new SsaBuilder();
        $this->ssa->reset();
        $this->resetCellGuardFrame();
        $this->cellSinkFnOverride = \ltrim($sym, '@');
        $this->locals = new LocalSlots();
        $this->cf = new ControlFlow();
        $this->arena = new ArenaContext();
        $this->rawRefCall = false;
        $this->spreadTail = null;
        $this->lastPadArgs = '';
        $this->vdResult = '';
        $this->vdArmList = '';
        $this->vdSiteArgc = 0;
        $this->dynamicMethodAbiDisabled = true;
        $this->noSpreadRoute = true;

        $objSlot = $this->ssa->allocReg();
        $argsSlot = $this->ssa->allocReg();
        $this->locals->slots['__mc_dyn_obj'] = $objSlot;
        $this->locals->slots['__mc_dyn_args'] = $argsSlot;
        // The call site comes in, so a shared arm pushes the frame of whoever called it.
        $this->useSiteTraceParams();
        $body = 'define hidden i64 ' . $sym . "(i64 %obj, ptr %args, i64 %btline, ptr %btfile) {\nentry:\n";
        $body .= '  ' . $objSlot . " = alloca i64\n  store i64 %obj, ptr " . $objSlot . "\n";
        $body .= '  ' . $argsSlot . " = alloca i64\n";
        $body .= "  %argsI = ptrtoint ptr %args to i64\n  store i64 %argsI, ptr " . $argsSlot . "\n";
        $recv = new \Compile\Mir\LoadLocal('__mc_dyn_obj', $rt);
        $call = new \Compile\Mir\MethodCall_($recv, $m, $this->packDynVariadicArgs($recv, $m, $this->dynSpreadArmArgs($fixedN, $packT)), $retT);
        $call->srcArgc = $srcArgc;
        $body .= $this->emitMethodCall($call);
        $body .= $this->boxToCell($retT);
        $body .= '  ret i64 ' . $this->lastValue . "\n}\n\n";
        if ($this->irIsClosed($body)) {
            $this->dynamicMethodHelpers[$key] = $body;
        } else {
            $this->dynArmSyms[$key] = '';
        }

        $this->noSpreadRoute = $oldNoSpreadRoute;
        $this->btLineOverride = $oldBtLine;
        $this->btFileOverride = $oldBtFile;
        $this->btLineOverrideSsa = $oldBtSsa;
        $this->ssa = $oldSsa;
        $this->locals = $oldLocals;
        $this->cf = $oldCf;
        $this->arena = $oldArena;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        $this->rawRefCall = $oldRawRef;
        $this->spreadTail = $oldSpread;
        $this->lastPadArgs = $oldPad;
        $this->vdResult = $oldVdResult;
        $this->vdArmList = $oldVdArm;
        $this->vdSiteArgc = $oldVdArgc;
        $this->dynamicMethodAbiDisabled = $oldAbiDisabled;
        $this->rt->needsBacktrace = $oldNeedsBacktrace;
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;
        return $this->dynArmSyms[$key];
    }
    /** Some operand of the dynamic call is not a local yet, and every such one
     *  is a read {@see dynHoistableRead} can take once. */
    private function dynOperandsNeedHoist(\Compile\Mir\DynProp_ $dp, \Compile\Mir\Invoke_ $iv): bool
    {
        /** @var Node[] $ops */
        $ops = [$dp->object, $dp->name];
        /** @var Node[] $packOps */
        $packOps = [];
        foreach ($iv->args as $a) {
            if ($a->kind === Node::KIND_SPREAD) {
                $po = $this->asSpreadNode($a)->operand;
                $packOps[] = $po;
                $ops[] = $po;
            } else {
                $ops[] = $a;
            }
        }
        $need = false;
        $refMayBind = null;
        foreach ($ops as $o) {
            if ($o->kind === Node::KIND_LOAD_LOCAL || $o->kind === Node::KIND_STRING_CONST) { continue; }
            // A property / element ARGUMENT held in a slot is a copy: a candidate
            // taking a by-ref param would bind the copy, not the lvalue.
            if ($o->kind === Node::KIND_PROPERTY_ACCESS || $o->kind === Node::KIND_ARRAY_ACCESS) {
                if ($refMayBind === null) {
                    $cands = $this->dynMethodCandidates($dp->object->type, $this->siteArgc($iv->args));
                    $refMayBind = $cands !== null && $this->dynMethodHasRefParam($cands, \count($iv->args));
                }
                // An unpacked array is read by value: the dispatch hands the callee its elements
                // as a pack, so a copy of the array held in a slot binds nothing a by-ref arm could see.
                if ($refMayBind && $o !== $dp->object && $o !== $dp->name && !\in_array($o, $packOps, true)) { return false; }
            }
            if (!$this->dynHoistableRead($o)) { return false; }
            $need = true;
        }
        return $need;
    }

    /** A value that can be computed once and held in a slot: an int literal, a
     *  plain property / subscript chain rooted at a local, a call, a `new`, an assignment, or a concat (a dynamic name). A call's
     *  +1 result is no more owned here than in the per-arm inline path, which
     *  evaluates it in the one arm that runs and releases nothing either; what
     *  hoisting changes is that a site with a fresh receiver or argument takes
     *  the shared name chain instead of splicing one arm per candidate class. */
    private function dynHoistableRead(Node $n): bool
    {
        if ($n->kind === Node::KIND_LOAD_LOCAL || $n->kind === Node::KIND_INT_CONST
            || $n->kind === Node::KIND_STRING_CONST) {
            return true;
        }
        if ($n->kind === Node::KIND_CALL || $n->kind === Node::KIND_METHOD_CALL
            || $n->kind === Node::KIND_STATIC_CALL || $n->kind === Node::KIND_INVOKE
            || $n->kind === Node::KIND_CONCAT || $n->kind === Node::KIND_NEW_OBJ
            || $n->kind === Node::KIND_NEW_DYN_OBJ || $n->kind === Node::KIND_CLOSURE
            || $n->kind === Node::KIND_STORE_LOCAL || $n->kind === Node::KIND_STORE_PROPERTY
            || $n->kind === Node::KIND_ARRAY_LIT) {
            return true;
        }
        if ($n->kind === Node::KIND_TERNARY) {
            // `->{$c ? 'a' : 'b'}()`: a name picked between plain operands.
            $t = $this->asTernary($n);
            return $t->then !== null
                && ($t->then->kind === Node::KIND_STRING_CONST || $t->then->kind === Node::KIND_LOAD_LOCAL)
                && ($t->else_->kind === Node::KIND_STRING_CONST || $t->else_->kind === Node::KIND_LOAD_LOCAL);
        }
        if ($n->kind === Node::KIND_PROPERTY_ACCESS) { return $this->dynHoistableProp($n); }
        if ($n->kind === Node::KIND_ARRAY_ACCESS) { return $this->dynHoistableElem($n); }
        // `static::$dispatcher->$method(...)`: a static property read runs no user code.
        if ($n->kind === Node::KIND_STATIC_PROP) { return true; }
        return false;
    }

    private function dynHoistableProp(PropertyAccess_ $pa): bool
    {
        return \Compile\Mir\EscapeSummaries::plainPropRead($pa, $this->classes) && $this->dynHoistableRead($pa->object);
    }

    private function dynHoistableElem(\Compile\Mir\ArrayAccess_ $aa): bool
    {
        if (!$this->dynHoistableRead($aa->array)) { return false; }
        return $aa->index === null || $this->dynHoistableRead($aa->index);
    }

    /** Evaluate `$n` once into a fresh slot and answer a LoadLocal of it —
     *  a local or a string literal is already that. An ARGUMENT that is a fresh
     *  +1 temp ({@see freshRcArgFlavor}) is recorded in `$owned` (slot => flavor)
     *  for the caller to give back after the call, as an inline argument would be. */
    /**
     * @param array<string, string> $owned slot => flavor
     */
    private function dynHoistOperand(Node $n, string &$out, array &$owned, bool $isArg): Node
    {
        if ($n->kind === Node::KIND_LOAD_LOCAL || $n->kind === Node::KIND_STRING_CONST) { return $n; }
        $out .= $this->emitNode($n);
        $out .= $this->coerceToI64();
        $flavor = $n->kind === Node::KIND_ARRAY_LIT ? $this->mergedTempFlavor($n)
            : ($isArg ? $this->freshRcArgFlavor($n) : '');
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
        if ($flavor !== '') { $owned[$slot] = $flavor; }
        $name = '__mc_dynh_' . \substr($slot, 1);
        $this->locals->slots[$name] = $slot;
        return new \Compile\Mir\LoadLocal($name, $n->type);
    }

    /**
     * Rewrite `(f1, .., fn, ...$s)` to `(...[f1, .., fn, ...$s])` for a dynamic
     * method site that the packed-array ABI can serve. The literal is evaluated
     * after the receiver and the name, before any dispatch — php's order. Any
     * shape the packed path would not take is left alone.
     */
    private function packLeadingSpreadArgs(\Compile\Mir\DynProp_ $dp, \Compile\Mir\Invoke_ $iv): \Compile\Mir\Invoke_
    {
        $n = \count($iv->args);
        if ($n < 2 || $this->dynamicMethodAbiDisabled || !$this->dynamicMethodMeta) { return $iv; }
        if ($iv->args[$n - 1]->kind !== Node::KIND_SPREAD) { return $iv; }
        for ($i = 0; $i < $n - 1; $i++) {
            if ($iv->args[$i]->kind === Node::KIND_SPREAD) { return $iv; }
        }
        $candidates = $this->dynMethodCandidates($dp->object->type, -1);
        if ($candidates === null || \count($candidates) < 16) { return $iv; }
        $elems = [];
        foreach ($iv->args as $a) { $elems[] = new \Compile\Mir\ArrayElement_(null, $a); }
        $lit = new \Compile\Mir\ArrayLit($elems, Type::vec(Type::cell()));
        $lit->line = $iv->line;
        $sp = new \Compile\Mir\Spread_($lit, $lit->type);
        $iv2 = new \Compile\Mir\Invoke_($dp, [$sp], $iv->type);
        $iv2->line = $iv->line;
        return $iv2;
    }

    private function emitDynMethodCall(\Compile\Mir\DynProp_ $dp, \Compile\Mir\Invoke_ $iv): string
    {
        // `$o->$m($a, ...$rest)`: the packed-array ABI below takes ONE spread, so
        // a leading fixed argument sent the site down the per-candidate inline
        // chain (236 K IR lines for symfony's RedisClusterNodeProxy::__call).
        // `[$a, ...$rest]` IS that one array — build it once, here.
        $iv = $this->packLeadingSpreadArgs($dp, $iv);
        // Every shared path below wants its operands as LOCALS, because the
        // inline fallback re-emits them per arm. A plain READ — a property or
        // subscript chain off a local, or a call — is evaluated ONCE into a slot
        // here, so `$this->dispatcher->{$m}(...$args)` takes the table instead
        // of a 3 069-arm chain spliced into the site.
        if ($this->dynOperandsNeedHoist($dp, $iv)) {
            $out = '';
            /** @var array<string, string> $owned */
            $owned = [];
            $recvL = $this->dynHoistOperand($dp->object, $out, $owned, true);
            $nameL = $this->dynHoistOperand($dp->name, $out, $owned, false);
            $args = [];
            foreach ($iv->args as $a) {
                if ($a->kind === Node::KIND_SPREAD) {
                    $sp = $this->asSpreadNode($a);
                    $args[] = new \Compile\Mir\Spread_($this->dynHoistOperand($sp->operand, $out, $owned, false), $a->type);
                } else {
                    $args[] = $this->dynHoistOperand($a, $out, $owned, true);
                }
            }
            $dp2 = new \Compile\Mir\DynProp_($recvL, $nameL, $dp->type);
            $dp2->line = $dp->line;
            $dp2->scope = $dp->scope;
            $iv2 = new \Compile\Mir\Invoke_($dp2, $args, $iv->type);
            $iv2->line = $iv->line;
            $out .= $this->emitDynMethodCall($dp2, $iv2);
            $resReg = $this->lastValue;
            $resTy = $this->lastValueType;
            foreach ($owned as $slot => $flavor) {
                $v = $this->ssa->allocReg();
                $out .= '  ' . $v . ' = load i64, ptr ' . $slot . "\n";
                $out .= $this->rcReleaseReg($v, $flavor);
            }
            $this->lastValue = $resReg;
            $this->lastValueType = $resTy;
            return $out;
        }
        $recv = $dp->object;
        $nameNode = $dp->name;
        $methods = $this->dynMethodCandidates($recv->type, $this->siteArgc($iv->args));
        $this->dynRejectWhy = '';
        if ($methods !== null && $this->dynamicMethodMeta) {
            $viaTable = $this->emitDynMethodDispatch($dp, $iv, $methods);
            if ($viaTable !== null) { return $viaTable; }
        }
        if (\getenv('MANTICORE_DYNM_TRACE') !== false && $methods !== null && \count($methods) >= 16) {
            \error_log('DYNTAB no ' . $this->frame->name . ' meta=' . ($this->dynamicMethodMeta ? '1' : '0')
                . ' methods=' . (string)\count($methods) . ' recvType=' . (string)$recv->type->kind
                . ' why=' . $this->dynRejectWhy);
        }
        if ($methods === null) {
            // Erased receiver (cell/unknown): no static class set to enumerate.
            // Evaluate the name for side effects and yield null (open case).
            $out = $this->emitNode($nameNode);
            $this->lastValue = '0';
            $this->lastValueType = 'i64';
            return $out;
        }
        // A classless zero-argument call is the megamorphic shape that made
        // Doctrine\Common\Collections\Expr\ClosureExpressionVisitor::
        // getObjectFieldValue exceed 100 MB. Evaluate the local receiver once,
        // then let each name arm call a reusable fixed-name helper. The helper
        // performs the same erased receiver masking and virtual dispatch as the
        // inline MethodCall path; only the repeated code moves out of this fn.
        // A fixed argument list rides into the helper as extra i64 params. The
        // two contracts the zero-arg gate assumed away are now CHECKED, not
        // assumed: a SPREAD has no fixed arity to give the helper, and a by-ref
        // parameter needs the inline path's address discipline, which a value
        // parameter cannot carry. Anything unproven keeps the inline path.
        $argsOk = true;
        foreach ($iv->args as $a) {
            if ($a->kind === Node::KIND_SPREAD) { $argsOk = false; break; }
        }
        // ⚠ The by-ref veto is PER NAME, not per site. Keyed at the site it was
        // useless: ONE class anywhere in the program declaring a by-ref method
        // disabled the extraction for every erased dynamic call, and with 3 130
        // Symfony/Doctrine classes such a method certainly exists — the T6
        // prelude site stayed inline at 1 876 MB with the site-wide test.
        // (Third instance of this shape: `$hasBag` killed the property-reader
        // extraction the same way, and the bare-name borrow veto before it.)
        /** @var array<string, Type> $clean names the shared helper may serve */
        $clean = [];
        /** @var array<string, Type> $dirty names that must keep the inline path */
        $dirty = [];
        $argc = \count($iv->args);
        foreach ($methods as $m => $retT) {
            if ($argc > 0 && $this->dynMethodNameHasRefParam((string)$m, $argc)) {
                $dirty[$m] = $retT;
            } else {
                $clean[$m] = $retT;
            }
        }
        // A dirty remainder means the inline fallback is emitted BELOW the clean
        // chain, and it re-emits the receiver, the name and the arguments. Only
        // one of the two runs at runtime, but the operands are emitted twice, so
        // every one of them must be side-effect free to be evaluated twice. That
        // is the same reason the receiver is already required to be a local.
        $reEmitSafe = $nameNode->kind === Node::KIND_LOAD_LOCAL
            || $nameNode->kind === Node::KIND_STRING_CONST;
        foreach ($iv->args as $a) {
            if ($a->kind !== Node::KIND_LOAD_LOCAL && $a->kind !== Node::KIND_STRING_CONST) {
                $reEmitSafe = false;
                break;
            }
        }
        $canExtract = $argsOk
            && ($dirty === [] || $reEmitSafe)
            && ($dirty === [] || $recv->kind === Node::KIND_LOAD_LOCAL)
            && ($recv->type->kind === Type::KIND_CELL
                || $recv->type->kind === Type::KIND_UNKNOWN
                || $recv->type->kind === Type::KIND_UNION)
            && \count($clean) >= 16;
        if (\getenv('MANTICORE_DYNM_TRACE') !== false) {
            $argKinds = '';
            foreach ($iv->args as $a) { $argKinds .= ($argKinds === '' ? '' : ',') . $a->kind; }
            \error_log('DYNM ' . ($canExtract ? 'yes' : 'no')
                . ' ' . $this->frame->name . ' name=' . $nameNode->kind . ' argKinds=' . $argKinds
                . ': args=' . (string)$argc
                . ' argsOk=' . ($argsOk ? '1' : '0')
                . ' reEmitSafe=' . ($reEmitSafe ? '1' : '0')
                . ' recvKind=' . (string)$recv->kind
                . ' recvType=' . (string)$recv->type->kind
                . ' clean=' . (string)\count($clean) . ' dirty=' . (string)\count($dirty));
        }
        if ($canExtract) {
            $out = $this->emitNode($recv);
            $out .= $this->coerceToI64();
            $recvArg = $this->lastValue;
            $out .= $this->emitDynMemberKey($nameNode);
            $keyP = $this->lastValue;
            // Arguments are evaluated ONCE here, before the name chain — only
            // one arm runs, and the helper takes them as values. The inline path
            // re-emits them inside every arm for the same reason it re-emits the
            // receiver.
            $argVals = '';
            /** @var Type[] $argTypes */
            $argTypes = [];
            foreach ($iv->args as $a) {
                $out .= $this->emitNode($a);
                $out .= $this->coerceToI64();
                $argVals .= ', i64 ' . $this->lastValue;
                $argTypes[] = $a->type;
            }
            // ONE chain per SHAPE, called — not spliced into every site. With
            // no dirty remainder the chain reads only the receiver, the name
            // and the arguments, which is what parameters are for; everything
            // else (the name set, each name's helper symbol, the per-arg
            // coercion) is static metadata, so two sites agreeing on all of it
            // were emitting byte-identical blocks. `dynm.*` was 164.6 MB of a
            // 1.74 GB symfony-demo T5 module, the largest single family in it.
            if ($dirty === []) {
                $sym = $this->dynmChainFn($clean, $argTypes, $iv->line, $argc);
                if ($sym !== '') {
                    $r = $this->ssa->allocReg();
                    $out .= '  ' . $r . ' = call i64 @' . $sym . '(i64 ' . $recvArg
                          . ', ptr ' . $keyP . $argVals . ")\n";
                    $this->lastValue = $r;
                    $this->lastValueType = 'i64';
                    if ($iv->type->kind === Type::KIND_CELL) {
                        $this->markCellOpaque($this->lastValue);
                    }
                    return $out;
                }
            }
            $res = $this->ssa->allocReg();
            $out .= '  ' . $res . " = alloca i64\n";
            $out .= '  store i64 0, ptr ' . $res . "\n";
            $endL = $this->ssa->allocLabel('dynm.end');
            foreach ($clean as $m => $retT) {
                $hitL = $this->ssa->allocLabel('dynm.hit');
                $nextL = $this->ssa->allocLabel('dynm.next');
                $cmp = $this->ssa->allocReg();
                $out .= '  ' . $cmp . ' = call i32 @strcmp(ptr ' . $keyP . ', ptr ' . $this->litStr($m) . ")\n";
                $eq = $this->ssa->allocReg();
                $out .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
                $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
                $out .= $hitL . ":\n";
                $helper = $this->dynamicMethodZeroArgHelper($m, $retT, $iv->line, $argTypes);
                $r = $this->ssa->allocReg();
                $out .= '  ' . $r . ' = call i64 ' . $helper . '(i64 ' . $recvArg . $argVals . ")\n";
                $out .= '  store i64 ' . $r . ', ptr ' . $res . "\n";
                $out .= '  br label %' . $endL . "\n";
                $out .= $nextL . ":\n";
            }
            // No clean name matched. The by-ref names keep the exact inline
            // dispatcher, over the DIRTY subset only — so one such method in the
            // program costs its own arm, not the whole site's extraction.
            if ($dirty !== []) {
                $out .= $this->emitDynMethodInlineFallback($dp, $iv, $dirty);
                $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            }
            $out .= '  br label %' . $endL . "\n";
            $out .= $endL . ":\n";
            $loaded = $this->ssa->allocReg();
            $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
            $this->lastValue = $loaded;
            $this->lastValueType = 'i64';
            if ($iv->type->kind === Type::KIND_CELL) {
                $this->markCellOpaque($this->lastValue);
            }
            return $out;
        }
        // A trailing spread can use the compiler-owned uniform ABI when the
        // receiver/name/pack are already local values. The try-call returns a
        // hit bit, so unsupported by-ref/variadic methods and missing external
        // methods continue through the old inline dispatcher instead of being
        // converted into a false null result. Concrete arrays are boxed once;
        // an erased cell is stripped to its array payload for the same boxed
        // vec[cell] convention used by the trampoline.
        if (\count($iv->args) === 1 && $iv->args[0]->kind === Node::KIND_SPREAD) {
            $spread = $this->asSpreadNode($iv->args[0]);
            $packType = $spread->operand->type;
            $packElem = $packType->element;
            $localShape = $recv->kind === Node::KIND_LOAD_LOCAL
                && ($nameNode->kind === Node::KIND_LOAD_LOCAL
                    || $nameNode->kind === Node::KIND_STRING_CONST)
                && $spread->operand->kind === Node::KIND_LOAD_LOCAL;
            $packable = $packType->isVec() || $packType->kind === Type::KIND_CELL;
            $receiverShape = $recv->type->kind === Type::KIND_CELL
                || $recv->type->kind === Type::KIND_UNKNOWN
                || $recv->type->kind === Type::KIND_UNION
                || $recv->type->kind === Type::KIND_OBJ;
            if (!$this->dynamicMethodAbiDisabled
                && $localShape && $receiverShape && $packable && \count($methods) >= 16) {
                $out = $this->emitObjPtrOf($recv);
                $out .= $this->coerceToI64();
                $recvArg = $this->lastValue;
                $out .= $this->emitDynMemberKey($nameNode);
                $keyP = $this->lastValue;
                $res = $this->ssa->allocReg();
                $out .= '  ' . $res . " = alloca i64\n";
                $out .= '  store i64 0, ptr ' . $res . "\n";
                $fastEnd = $this->ssa->allocLabel('dynabi.end');
                $fallbackL = $this->ssa->allocLabel('dynabi.fallback');
                $invalidL = $this->ssa->allocLabel('dynabi.invalid');
                $packJoin = $this->ssa->allocLabel('dynabi.pack');
                $argsSlot = $this->ssa->allocReg();
                $out .= '  ' . $argsSlot . " = alloca ptr\n";
                $out .= $this->emitNode($spread->operand);
                if ($packType->kind === Type::KIND_CELL) {
                    $out .= $this->coerceToI64();
                    $cell = $this->lastValue;
                    $out .= $this->cellTagIr($cell);
                    $isArray = $this->ssa->allocReg();
                    $out .= '  ' . $isArray . " = icmp eq i64 " . $this->cellTagReg . ", 7\n";
                    $packGood = $this->ssa->allocLabel('dynabi.array');
                    $out .= '  br i1 ' . $isArray . ', label %' . $packGood . ', label %' . $invalidL . "\n";
                    $out .= $packGood . ":\n";
                    $payload = $this->ssa->allocReg();
                    $out .= '  ' . $payload . ' = and i64 ' . $cell . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
                    $argsP = $this->ssa->allocReg();
                    $out .= '  ' . $argsP . ' = inttoptr i64 ' . $payload . " to ptr\n";
                    $out .= '  store ptr ' . $argsP . ', ptr ' . $argsSlot . "\n";
                    $out .= '  br label %' . $packJoin . "\n";
                    $out .= $invalidL . ":\n";
                    $out .= $this->emitNamedFatal('PHP Fatal error: Only arrays and Traversables can be unpacked');
                    $out .= '  br label %' . $fastEnd . "\n";
                } else {
                    $out .= $this->coerceToPtr();
                    if ($packElem !== null
                        && $packElem->kind !== Type::KIND_CELL
                        && $packElem->kind !== Type::KIND_UNKNOWN
                    ) {
                        $out .= $this->emitVecToCellArray($packElem);
                        $out .= $this->cellToPtr();
                    }
                    $argsP = $this->lastValue;
                    $out .= '  store ptr ' . $argsP . ', ptr ' . $argsSlot . "\n";
                    $out .= '  br label %' . $packJoin . "\n";
                }
                $out .= $packJoin . ":\n";
                $argsP = $this->ssa->allocReg();
                $out .= '  ' . $argsP . ' = load ptr, ptr ' . $argsSlot . "\n";
                $hit = $this->ssa->allocReg();
                $out .= '  ' . $hit . ' = call i1 @__mc_dyn_method_try_call(i64 ' . $recvArg
                      . ', ptr ' . $keyP . ', ptr ' . $argsP . ', ptr ' . $res . ")\n";
                $out .= '  br i1 ' . $hit . ', label %' . $fastEnd . ', label %' . $fallbackL . "\n";
                $out .= $fallbackL . ":\n";
                // The synthesized PHP helper is safe only when every possible
                // implementation in this site accepts an unpacked by-value array.
                // This site-local gate removes the old module-wide veto while
                // preserving the exact inline path for any by-ref/variadic name.
                $unsafeNames = $this->dynamicMethodUnsupportedNames($methods, $dp->scope);
                if (\Compile\Stats::$on) {
                    \Compile\Stats::bump('dynamic.fallback.site_count', 1);
                    \Compile\Stats::bump('dynamic.fallback.site_candidates', \count($methods));
                    \Compile\Stats::bump('dynamic.fallback.site_unsafe', \count($unsafeNames));
                }
                $hasSharedFallback = isset($this->sigs->paramTypes['__mc_dyn_spread_fallback']);
                if ($hasSharedFallback && $unsafeNames === []) {
                    $keyI = $this->ssa->allocReg();
                    $argsI = $this->ssa->allocReg();
                    $out .= '  ' . $keyI . ' = ptrtoint ptr ' . $keyP . " to i64\n";
                    $out .= '  ' . $argsI . ' = ptrtoint ptr ' . $argsP . " to i64\n";
                    $recvCell = $this->ssa->allocReg();
                    $out .= '  ' . $recvCell . ' = or i64 ' . $recvArg . ', ' . (string)\Compile\MemoryAbi::CELL_OBJ . "\n";
                    $fallbackValue = $this->ssa->allocReg();
                    $out .= '  ' . $fallbackValue . ' = call i64 @manticore___mc_dyn_spread_fallback(i64 ' . $recvCell
                          . ', i64 ' . $keyI . ', i64 ' . $argsI . ")\n";
                    $out .= '  store i64 ' . $fallbackValue . ', ptr ' . $res . "\n";
                    $out .= '  br label %' . $fastEnd . "\n";
                } elseif ($hasSharedFallback && $unsafeNames !== []) {
                    // Mixed sites stay exact for by-ref/variadic names: guard
                    // only that finite unsafe subset and send every other name
                    // (including an unknown name) through the shared safe helper.
                    // The latter is reached only after try_call already handled
                    // declared rows and class-specific __call.
                    $inlineL = $this->ssa->allocLabel('dynabi.inline');
                    $safeL = $this->ssa->allocLabel('dynabi.safe');
                    $nextGuard = $safeL;
                    $guards = '';
                    $unsafeList = \array_keys($unsafeNames);
                    for ($ui = \count($unsafeList) - 1; $ui >= 0; $ui = $ui - 1) {
                        $guardL = $this->ssa->allocLabel('dynabi.guard');
                        $cmp = $this->ssa->allocReg();
                        $eq = $this->ssa->allocReg();
                        $guards = $guardL . ":\n"
                            . '  ' . $cmp . ' = call i32 @strcmp(ptr ' . $keyP . ', ptr '
                            . $this->litStr($unsafeList[$ui]) . ")\n"
                            . '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n"
                            . '  br i1 ' . $eq . ', label %' . $inlineL . ', label %' . $nextGuard . "\n"
                            . $guards;
                        $nextGuard = $guardL;
                    }
                    // The current block is the fallback label; begin its guard
                    // chain with the first generated guard label's body.
                    $firstGuard = $nextGuard;
                    $out .= '  br label %' . $firstGuard . "\n";
                    $out .= $guards;
                    $out .= $inlineL . ":\n";
                    // Only names proven unsafe at this site need the old
                    // literal-call dispatcher. Keeping all candidates here
                    // would preserve the original fat strcmp chain and erase
                    // the benefit of the shared safe helper.
                    $inlineMethods = \array_intersect_key($methods, $unsafeNames);
                    $fallbackOut = $this->emitDynMethodInlineFallback($dp, $iv, $inlineMethods);
                    $fallbackValue = $this->lastValue;
                    $out .= $fallbackOut;
                    $out .= '  store i64 ' . $fallbackValue . ', ptr ' . $res . "\n";
                    $out .= '  br label %' . $fastEnd . "\n";
                    $out .= $safeL . ":\n";
                    $keyI = $this->ssa->allocReg();
                    $argsI = $this->ssa->allocReg();
                    $out .= '  ' . $keyI . ' = ptrtoint ptr ' . $keyP . " to i64\n";
                    $out .= '  ' . $argsI . ' = ptrtoint ptr ' . $argsP . " to i64\n";
                    $recvCell = $this->ssa->allocReg();
                    $out .= '  ' . $recvCell . ' = or i64 ' . $recvArg . ', ' . (string)\Compile\MemoryAbi::CELL_OBJ . "\n";
                    $fallbackValue = $this->ssa->allocReg();
                    $out .= '  ' . $fallbackValue . ' = call i64 @manticore___mc_dyn_spread_fallback(i64 ' . $recvCell
                          . ', i64 ' . $keyI . ', i64 ' . $argsI . ")\n";
                    $out .= '  store i64 ' . $fallbackValue . ', ptr ' . $res . "\n";
                    $out .= '  br label %' . $fastEnd . "\n";
                } else {
                    $fallbackOut = $this->emitDynMethodInlineFallback($dp, $iv, $methods);
                    $fallbackValue = $this->lastValue;
                    $out .= $fallbackOut;
                    $out .= '  store i64 ' . $fallbackValue . ', ptr ' . $res . "\n";
                    $out .= '  br label %' . $fastEnd . "\n";
                }
                $out .= $fastEnd . ":\n";
                $loaded = $this->ssa->allocReg();
                $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
                $this->lastValue = $loaded;
                $this->lastValueType = 'i64';
                if ($iv->type->kind === Type::KIND_CELL) {
                    $this->markCellOpaque($this->lastValue);
                }
                return $out;
            }
        }
        return $this->emitDynMethodInlineFallback($dp, $iv, $methods);
    }

    /**
     * The symbol of the shared name chain for this SHAPE, or '' to stay inline.
     *
     * The shape is the clean name set with each name's return type, plus the
     * argument types — exactly what {@see dynamicMethodZeroArgHelper} keys its
     * own helpers on, so two sites that agree here call the same per-name
     * helpers from the same arms. The site's LINE is deliberately not in the
     * key: the helper does not carry it either.
     *
     * ⚠ A body is only a function if it is CLOSED — {@see irIsClosed}. The
     * arms here call helpers that take the parameters, but the check stays:
     * a shape it cannot prove is only ever a missed saving.
     *
     * @param array<string, Type> $clean
     * @param Type[]              $argTypes
     */
    private function dynmChainFn(array $clean, array $argTypes, int $line, int $argc): string
    {
        $key = (string)$argc;
        foreach ($clean as $m => $retT) {
            $key .= '|' . (string)$m . ':' . (string)$retT->kind . ':' . ($retT->class ?? '');
        }
        foreach ($argTypes as $at) {
            $key .= '|a' . (string)$at->kind . ':' . ($at->class ?? '');
        }
        if (isset($this->dynmSyms[$key])) { return $this->dynmSyms[$key]; }
        $sym = $this->mirHelperSym($this->keyedHelperName('__mir_dynm_', $key));
        // Registered BEFORE the body is built, for the reason
        // {@see emitVirtualDispatch} gives: a half-built registry is the one
        // state that would emit two bodies for one symbol.
        $this->dynmSyms[$key] = $sym;
        $params = 'i64 %dm.recv, ptr %dm.key';
        $thunkArgs = '';
        for ($i = 0; $i < $argc; $i++) {
            $params .= ', i64 %dm.a' . (string)$i;
            $thunkArgs .= ', i64 %dm.a' . (string)$i;
        }
        $this->rt->needsStrcmp = true;
        $res = $this->ssa->allocReg();
        $body = '  ' . $res . " = alloca i64\n";
        $body .= '  store i64 0, ptr ' . $res . "\n";
        $endL = $this->ssa->allocLabel('dynm.end');
        // Every arm calls a per-name helper with the SAME signature — that is
        // what the shape key guarantees — so the names are a TABLE and the body
        // is one probe plus one indirect call. No thunk is needed here; the
        // helpers already are the uniform ABI.
        if (\count($clean) >= self::DYNF_TABLE_MIN) {
            $rows = [];
            foreach ($clean as $m => $retT) {
                $rows[$m] = $this->dynamicMethodZeroArgHelper($m, $retT, $line, $argTypes);
            }
            $this->dynfExtraBodies .= $this->dynfLookupFn();
            $pair = $this->dynfTable($rows);
            $fnp = $this->ssa->allocReg();
            $body .= '  ' . $fnp . ' = call ptr @__mc_dynf_lookup(ptr %dm.key, ptr '
                   . $pair[0] . ', i64 ' . (string)$pair[1] . ")\n";
            $hitb = $this->ssa->allocReg();
            $body .= '  ' . $hitb . ' = icmp ne ptr ' . $fnp . ", null\n";
            $tabL = $this->ssa->allocLabel('dynm.tab');
            $body .= '  br i1 ' . $hitb . ', label %' . $tabL . ', label %' . $endL . "\n";
            $body .= $tabL . ":\n";
            $rr = $this->ssa->allocReg();
            $body .= '  ' . $rr . ' = call i64 ' . $fnp . '(i64 %dm.recv' . $thunkArgs . ")\n";
            $body .= '  store i64 ' . $rr . ', ptr ' . $res . "\n";
            $body .= '  br label %' . $endL . "\n";
            $body .= $endL . ":\n";
            $ld0 = $this->ssa->allocReg();
            $body .= '  ' . $ld0 . ' = load i64, ptr ' . $res . "\n";
            if (!$this->irIsClosed($body . '  ret i64 ' . $ld0 . "\n")) {
                unset($this->dynmSyms[$key]);
                return '';
            }
            $this->dynmExtraBodies .= 'define linkonce_odr i64 @' . $sym . '(' . $params
                . ") noinline optnone {\nentry:\n" . $body . '  ret i64 ' . $ld0 . "\n}\n\n";
            return $sym;
        }
        foreach ($clean as $m => $retT) {
            $hitL = $this->ssa->allocLabel('dynm.hit');
            $nextL = $this->ssa->allocLabel('dynm.next');
            $cmp = $this->ssa->allocReg();
            $body .= '  ' . $cmp . ' = call i32 @strcmp(ptr %dm.key, ptr ' . $this->litStr($m) . ")\n";
            $eq = $this->ssa->allocReg();
            $body .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
            $body .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
            $body .= $hitL . ":\n";
            $helper = $this->dynamicMethodZeroArgHelper($m, $retT, $line, $argTypes);
            $r = $this->ssa->allocReg();
            $body .= '  ' . $r . ' = call i64 ' . $helper . '(i64 %dm.recv' . $thunkArgs . ")\n";
            $body .= '  store i64 ' . $r . ', ptr ' . $res . "\n";
            $body .= '  br label %' . $endL . "\n";
            $body .= $nextL . ":\n";
        }
        $body .= '  br label %' . $endL . "\n";
        $body .= $endL . ":\n";
        $ld = $this->ssa->allocReg();
        $body .= '  ' . $ld . ' = load i64, ptr ' . $res . "\n";
        if (!$this->irIsClosed($body . '  ret i64 ' . $ld . "\n")) {
            unset($this->dynmSyms[$key]);
            return '';
        }
        $this->dynmExtraBodies .= 'define linkonce_odr i64 @' . $sym . '(' . $params
            . ") noinline optnone {\nentry:\n" . $body . '  ret i64 ' . $ld . "\n}\n\n";
        return $sym;
    }

    /** Existing name-chain dispatcher, retained as the semantic fallback when
     * the lightweight table has no ordinary/magic entry for this runtime name. */
    /**
     * `$o->$m(args)` through the class's method table, with php's visibility:
     * `__mc_dyn_method_dispatch` runs a method the call site's scope may see,
     * sends one it may not (or an undeclared name) to `__call` or throws php's
     * Error. Inline arms remain only for the names the table cannot run — a
     * by-ref or variadic signature, an abstract row, a prelude class without a
     * table — and those arms re-emit the operands, so they need plain locals.
     *
     * Replaces, for every shape it accepts, the name chains that spliced one
     * arm per method in the PROGRAM into the site (1 391 arms in
     * TraceableEventDispatcher::__call) and that called private methods from
     * any scope and answered an unknown name with null. Null = not this shape;
     * the caller keeps the older paths.
     *
     * @param array<string, Type> $methods
     */
    private function emitDynMethodDispatch(\Compile\Mir\DynProp_ $dp, \Compile\Mir\Invoke_ $iv, array $methods): ?string
    {
        $recv = $dp->object;
        $rk = $recv->type->kind;
        if ($rk !== Type::KIND_CELL && $rk !== Type::KIND_UNKNOWN
            && $rk !== Type::KIND_UNION && $rk !== Type::KIND_OBJ) {
            $this->dynRejectWhy = 'recv_kind'; if (\Compile\Stats::$on) { \Compile\Stats::bump('dynd.reject.recv_kind', 1); }
            return null;
        }
        $argc = \count($iv->args);
        /** @var Node[] $fixedArgs */
        $fixedArgs = $iv->args;
        $pack = null;
        $packElem = null;
        $packCell = false;
        $packErased = false;
        foreach ($iv->args as $i => $a) {
            if ($a->kind !== Node::KIND_SPREAD) { continue; }
            if ($argc !== 1) { $this->dynRejectWhy = 'multi_spread'; if (\Compile\Stats::$on) { \Compile\Stats::bump('dynd.reject.multi_spread', 1); } return null; }
            $op = $this->asSpreadNode($a)->operand;
            // `...[a, b]` is the argument list `a, b`.
            if ($op instanceof \Compile\Mir\ArrayLit) {
                $fixedArgs = [];
                foreach ($op->elements as $e) {
                    if ($e->key !== null || $e->value->kind === Node::KIND_SPREAD) { $this->dynRejectWhy = 'keyed_spread'; if (\Compile\Stats::$on) { \Compile\Stats::bump('dynd.reject.keyed_spread', 1); } return null; }
                    $fixedArgs[] = $e->value;
                }
                continue;
            }
            $pt = $op->type;
            $packCell = $pt->kind === Type::KIND_CELL;
            // A bare `array $p` is KIND_UNKNOWN: an erased array word, read through the
            // 48-bit payload mask as every other spread operand is ({@see emitSpreadOperand}).
            $packErased = $pt->kind === Type::KIND_UNKNOWN;
            if ((!$pt->isVec() && !$packCell && !$packErased) || $op->kind !== Node::KIND_LOAD_LOCAL) { $this->dynRejectWhy = 'pack_shape:' . $pt->kind . '/' . ($pt->key === null ? 'nokey' : $pt->key->kind) . '/' . ($pt->element === null ? 'noel' : $pt->element->kind) . ' op=' . (string)$op->kind; if (\Compile\Stats::$on) { \Compile\Stats::bump('dynd.reject.pack_shape', 1); } return null; }
            $el = $pt->element;
            if (!$packCell && $el !== null && $el->kind !== Type::KIND_CELL && $el->kind !== Type::KIND_UNKNOWN) {
                $packElem = $el;
            }
            $pack = $op;
        }
        $needsNodes = false;
        /** @var array<string, bool> $nodeNames */
        $nodeNames = [];
        $inline = $this->dynInlineOnlyNames($methods, $needsNodes, $nodeNames);
        // A site whose ONLY argument is one spread of a cell-element pack hands every holder its
        // arguments out of that pack — by-ref and variadic names included — so nothing of the
        // caller's own argument nodes is needed and those names share the helper too. Kept inline
        // they cost ~20 KB an arm, once per late-static-binding copy of a forwarder (Laravel's
        // Facade::__callStatic: 268 names x 46 copies).
        if ($needsNodes && $pack !== null && $argc === 1 && $packElem === null) {
            $needsNodes = false;
            $nodeNames = [];
        }
        // A by-ref / variadic arm binds the caller's own argument EXPRESSIONS, so
        // those must be safe to emit a second time. Every other arm (a prelude
        // class's by-value method) reads the arguments back out of the packed
        // array, so only the receiver and the name are re-read.
        if ($inline !== []) {
            if ($needsNodes ? !$this->dynOperandsPlain($dp, $iv)
                            : !($this->dynPureRead($dp->object)
                                && ($dp->name->kind === Node::KIND_STRING_CONST || $this->dynPureRead($dp->name)))) {
                $whyArgs = '';
                foreach ($iv->args as $wa) { $whyArgs .= $wa->kind . ','; }
                $this->dynRejectWhy = 'operands obj=' . $dp->object->kind . ' name=' . $dp->name->kind . ' args=' . $whyArgs; if (\Compile\Stats::$on) { \Compile\Stats::bump('dynd.reject.operands', 1); }
                return null;
            }
        }

        $out = $this->emitObjPtrOf($recv);
        $out .= $this->coerceToI64();
        $recvArg = $this->lastValue;
        $out .= $this->emitDynMemberKey($dp->name);
        $keyP = $this->lastValue;
        // A borrowed cell pack rides as is; a concrete-element one is rebuilt
        // as cells (the trampoline's contract) and that copy is ours to drop.
        $fresh = $pack === null || $packElem !== null;
        if ($pack !== null && $packErased) {
            $out .= $this->emitNode($pack);
            $out .= $this->cellToPtr();
        } elseif ($pack !== null && $packCell) {
            // An untyped `array $parameters` rides as a cell: strip the tag to
            // the vec[cell] payload the trampolines take, as the ABI path does.
            $out .= $this->emitNode($pack);
            $out .= $this->coerceToI64();
            $packCellReg = $this->lastValue;
            $out .= $this->cellTagIr($packCellReg);
            $isArr = $this->ssa->allocReg();
            $out .= '  ' . $isArr . ' = icmp eq i64 ' . $this->cellTagReg . ", 7\n";
            $packGood = $this->ssa->allocLabel('dynd.array');
            $packBad = $this->ssa->allocLabel('dynd.nonarray');
            $out .= '  br i1 ' . $isArr . ', label %' . $packGood . ', label %' . $packBad . "\n";
            $out .= $packBad . ":\n";
            $out .= $this->emitNamedFatal('PHP Fatal error: Only arrays and Traversables can be unpacked');
            $out .= "  unreachable\n";
            $out .= $packGood . ":\n";
            $payload = $this->ssa->allocReg();
            $out .= '  ' . $payload . ' = and i64 ' . $packCellReg . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
            $argsPtr = $this->ssa->allocReg();
            $out .= '  ' . $argsPtr . ' = inttoptr i64 ' . $payload . " to ptr\n";
            $this->lastValue = $argsPtr;
        } elseif ($pack !== null) {
            $out .= $this->emitNode($pack);
            $out .= $this->coerceToPtr();
            if ($packElem !== null) {
                $out .= $this->emitVecToCellArray($packElem);
                $out .= $this->cellToPtr();
            }
        } else {
            $elems = [];
            foreach ($fixedArgs as $a) { $elems[] = new \Compile\Mir\ArrayElement_(null, $a); }
            $out .= $this->emitNode(new \Compile\Mir\ArrayLit($elems, Type::vec(Type::cell())));
            $out .= $this->coerceToPtr();
        }
        $argsP = $this->lastValue;
        $anyScope = $dp->scope === \Compile\Mir\DynProp_::ANY_SCOPE;
        [$relSym, $relN] = $anyScope ? ['null', -1] : $this->dynScopeRelated($dp->scope);
        $scopeArg = $this->litStr($anyScope ? '' : $dp->scope);
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $res . "\n";
        $this->rt->needsStrcmp = true;
        $hit = $this->ssa->allocReg();
        $out .= $this->btSiteStore($iv->line);
        $out .= '  ' . $hit . ' = call i1 @__mc_dyn_method_dispatch(i64 ' . $recvArg . ', ptr ' . $keyP
              . ', ptr ' . $argsP . ', ptr ' . $scopeArg . ', ptr ' . $relSym
              . ', i64 ' . (string)$relN . ', ptr ' . $res . ")\n";
        if ($this->rt->needsBacktrace) {
            // A miss ran no trampoline: the slots must not locate a later, unrelated one.
            $out .= "  store i64 0, ptr @__mir_bt_site_line\n  store ptr null, ptr @__mir_bt_site_file\n";
        }
        $endL = $this->ssa->allocLabel('dynd.end');
        $inlL = $this->ssa->allocLabel('dynd.inline');
        $out .= '  br i1 ' . $hit . ', label %' . $endL . ', label %' . $inlL . "\n";
        $out .= $inlL . ":\n";
        // The names whose every holder reads its arguments from the pack go to
        // a shared helper; only a by-ref / variadic name keeps an inline arm
        // over the caller's own argument nodes, ahead of the helper call.
        /** @var array<string, Type> $packNames */
        $packNames = [];
        foreach ($inline as $m => $mt) {
            if (!isset($nodeNames[(string)$m])) { $packNames[(string)$m] = $mt; }
        }
        $inlSym = $packNames !== []
            ? $this->dynamicMethodSpreadFallbackHelper($dp, $packNames, $pack !== null ? -1 : \count($fixedArgs), $iv->type)
            : '';
        if ($inlSym !== '') {
            foreach ($inline as $m => $retT) {
                if (isset($packNames[(string)$m])) { continue; }
                $hitL = $this->ssa->allocLabel('dynm.hit');
                $nextL = $this->ssa->allocLabel('dynm.next');
                $cmp = $this->ssa->allocReg();
                $out .= '  ' . $cmp . ' = call i32 @strcmp(ptr ' . $keyP . ', ptr ' . $this->litStr((string)$m) . ")\n";
                $eq = $this->ssa->allocReg();
                $out .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
                $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
                $out .= $hitL . ":\n";
                $out .= $this->emitMethodCall(new \Compile\Mir\MethodCall_($recv, (string)$m, $iv->args, $retT));
                $out .= $this->boxToCell($retT);
                $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
                $out .= '  br label %' . $endL . "\n";
                $out .= $nextL . ":\n";
            }
            // The receiver is a pure read here ({@see dynPureRead} above): read
            // again in its own representation, which the helper's local is typed as.
            $out .= $this->emitNode($recv);
            $out .= $this->coerceToI64();
            $fr = $this->ssa->allocReg();
            $out .= '  ' . $fr . ' = call i64 ' . $inlSym . '(i64 ' . $this->lastValue . ', ptr ' . $keyP
                  . ', ptr ' . $argsP . ")\n";
            $out .= '  store i64 ' . $fr . ', ptr ' . $res . "\n";
        } elseif ($inline !== []) {
            $ivArms = $iv;
            if (!$needsNodes) {
                $argsName = '__dynd_args' . \substr($this->ssa->allocReg(), 2);
                $argsSlot = $this->ssa->allocReg();
                $out .= '  ' . $argsSlot . " = alloca i64\n";
                $asI = $this->ssa->allocReg();
                $out .= '  ' . $asI . ' = ptrtoint ptr ' . $argsP . " to i64\n";
                $out .= '  store i64 ' . $asI . ', ptr ' . $argsSlot . "\n";
                $this->locals->slots[$argsName] = $argsSlot;
                $vecT = Type::vec(Type::cell());
                $armArgs = [];
                if ($pack !== null) {
                    $armArgs[] = new \Compile\Mir\Spread_(new \Compile\Mir\LoadLocal($argsName, $vecT), Type::cell());
                } else {
                    foreach ($fixedArgs as $i => $_a) {
                        $armArgs[] = new \Compile\Mir\ArrayAccess_(new \Compile\Mir\LoadLocal($argsName, $vecT),
                            new \Compile\Mir\IntConst((int)$i, Type::int_()), Type::cell());
                    }
                }
                $ivArms = new \Compile\Mir\Invoke_($dp, $armArgs, $iv->type);
            }
            $out .= $this->emitDynMethodInlineFallback($dp, $ivArms, $inline);
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        }
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        // After the arms: a by-value arm reads its arguments out of this array.
        if ($fresh) {
            $ai = $this->ssa->allocReg();
            $out .= '  ' . $ai . ' = ptrtoint ptr ' . $argsP . " to i64\n";
            $out .= $this->rcReleaseReg($ai, 'veccell');
        }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        $this->markCellOpaque($r);
        return $out;
    }

    /**
     * The candidate names `__mc_dyn_method_dispatch` can hand back unrun: some
     * class declaring the name has no uniform trampoline for it (by-ref,
     * variadic, abstract) or no method table at all (prelude, struct).
     *
     * @param array<string, Type> $methods
     * @return array<string, Type>
     * @param array<string, bool> $nodeNames
     */
    private function dynInlineOnlyNames(array $methods, bool &$needsNodes, array &$nodeNames): array
    {
        $out = [];
        $needsNodes = false;
        foreach ($methods as $m => $rt) {
            foreach ($this->methodHolders((string)$m) as $cn => $decl) {
                $cd = $this->classes[$cn];
                $mm = $this->classes[$decl]->methodMeta[(string)$m] ?? null;
                // An abstract row belongs to a class that is never the receiver:
                // the concrete class in hand has its own row.
                if ($mm !== null && $mm->isAbstract) { continue; }
                $sigOk = $mm !== null && \Compile\Mir\Passes\TrampolineSynth::invokable($mm);
                $inTable = !$cd->isStruct && !$cd->isPreludeClass;
                $trampOk = $inTable && isset($this->sigs->paramTypes[
                    \Compile\Mir\Passes\TrampolineSynth::symBase($decl, (string)$m)]);
                if ($sigOk && $trampOk) { continue; }
                if (\Compile\Stats::$on) {
                    \Compile\Stats::bump(!$sigOk ? 'dynd.inline.signature'
                        : (!$inTable ? 'dynd.inline.no_table' : 'dynd.inline.no_tramp'), 1);
                }
                $out[$m] = $rt;
                // Only a by-ref / variadic signature (or one we cannot see) needs
                // the caller's argument expressions; a table-less class's
                // by-value method takes them from the packed array.
                // A method a prelude class declares has no trampoline even when a
                // user class inherits it (Exception::__toString in every user
                // exception) — by-value all the same.
                $declPrelude = $this->classes[$decl]->isPreludeClass;
                if (!$sigOk || ($inTable && !$declPrelude)) { $needsNodes = true; $nodeNames[(string)$m] = true; }
            }
        }
        return $out;
    }

    /** Receiver, name and every argument can be emitted twice: plain locals/literals. */
    private function dynOperandsPlain(\Compile\Mir\DynProp_ $dp, \Compile\Mir\Invoke_ $iv): bool
    {
        if (!$this->dynPureRead($dp->object)) { return false; }
        $nk = $dp->name->kind;
        if ($nk !== Node::KIND_STRING_CONST && !$this->dynPureRead($dp->name)) { return false; }
        foreach ($iv->args as $a) {
            $x = $a->kind === Node::KIND_SPREAD ? $this->asSpreadNode($a)->operand : $a;
            // A read with no side effect — `$a[$i]` in usort's `$cmp($a[$i], $a[$j])` —
            // is safe to emit again; a by-ref arm binds the same element.
            if (!$this->dynHoistableRead($x)) { return false; }
        }
        return true;
    }

    /** A side-effect-free read — a local, `$cb[0]` / `$cb[1]` of a callable array, a plain property chain. */
    private function dynPureRead(Node $n): bool
    {
        return $this->dynHoistableRead($n);
    }

    /**
     * The classes a protected method's declarer may be for scope `$scope` to see
     * it — the scope's ancestors and descendants — as a `[n x ptr]` of names.
     *
     * @return array{string, int} [symbol or 'null', n]
     */
    private function dynScopeRelated(string $scope): array
    {
        if ($scope === '') { return ['null', 0]; }
        if (isset($this->dynScopeRelTables[$scope])) { return $this->dynScopeRelTables[$scope]; }
        $names = [];
        foreach ($this->classes as $cd) {
            if ($cd->name === $scope) { continue; }
            if ($this->classIsA($cd->name, $scope) || $this->classIsA($scope, $cd->name)) {
                $names[] = 'ptr ' . $this->litStr(\ltrim($cd->name, '\\'));
            }
        }
        if ($names === []) {
            $this->dynScopeRelTables[$scope] = ['null', 0];
            return ['null', 0];
        }
        $sym = '@.dynd.rel.' . $this->keyedHelperName('', 'rel|' . $scope);
        $this->dynfExtraBodies .= $sym . ' = private unnamed_addr constant [' . (string)\count($names)
            . ' x ptr] [' . \implode(', ', $names) . "]\n";
        $this->dynScopeRelTables[$scope] = [$sym, \count($names)];
        return [$sym, \count($names)];
    }

    /**
     * A synthesized MethodCall_ skips the lowering that packs trailing
     * arguments into a variadic parameter's vec, so the callee read the first
     * scalar as the vec pointer and answered an empty value. Pack them here.
     *
     * @param Node[] $args
     * @return Node[]
     */
    private function packDynVariadicArgs(Node $recv, string $m, array $args): array
    {
        foreach ($args as $a) {
            if ($a->kind === Node::KIND_SPREAD) { return $args; }
        }
        $holder = '';
        $cls = $recv->type->class ?? '';
        if ($cls !== '' && isset($this->classes[$cls])) {
            $holder = $this->resolveMethodClass($cls, $m);
        } else {
            foreach ($this->methodHolders($m) as $decl) {
                if (\in_array(true, $this->sigs->variadicParams[$decl . '__' . $m] ?? [], true)) { $holder = $decl; break; }
            }
        }
        if ($holder === '') { return $args; }
        $key = $holder . '__' . $m;
        $vi = -1;
        foreach ($this->sigs->variadicParams[$key] ?? [] as $i => $v) {
            if ($v) { $vi = $i; }
        }
        // Param 0 is $this, so the variadic sits at argument index $vi - 1.
        $vt = $this->sigs->paramTypes[$key][$vi] ?? null;
        if ($vi < 1 || $vt === null) { return $args; }
        $out = [];
        $rest = [];
        foreach ($args as $i => $a) {
            if ($i < $vi - 1) { $out[] = $a; } else { $rest[] = new \Compile\Mir\ArrayElement_(null, $a); }
        }
        $out[] = new \Compile\Mir\ArrayLit($rest, $vt);
        return $out;
    }

    /**
     * @param array<string, Type> $methods
     */
    private function emitDynMethodInlineFallback(\Compile\Mir\DynProp_ $dp, \Compile\Mir\Invoke_ $iv, array $methods, ?int $armFixedN = null): string
    {
        $recv = $dp->object;
        $nameNode = $dp->name;
        $this->rt->needsStrcmp = true;
        $out = $this->emitDynMemberKey($nameNode);
        $keyP = $this->lastValue;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $res . "\n";
        $endL = $this->ssa->allocLabel('dynm.end');
        foreach ($methods as $m => $retT) {
            $hitL = $this->ssa->allocLabel('dynm.hit');
            $nextL = $this->ssa->allocLabel('dynm.next');
            $cmp = $this->ssa->allocReg();
            $out .= '  ' . $cmp . ' = call i32 @strcmp(ptr ' . $keyP . ', ptr ' . $this->litStr($m) . ")\n";
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
            $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
            $out .= $hitL . ":\n";
            $armSym = $armFixedN === null ? '' : $this->dynamicMethodSpreadArmHelper($recv->type, $armFixedN, (string)$m, $retT);
            if ($armSym !== '') {
                $ro = $this->ssa->allocReg();
                $out .= '  ' . $ro . ' = load i64, ptr ' . $this->locals->slots['__mc_dyn_obj'] . "\n";
                $ra = $this->ssa->allocReg();
                $out .= '  ' . $ra . ' = load i64, ptr ' . $this->locals->slots['__mc_dyn_args'] . "\n";
                $rp = $this->ssa->allocReg();
                $out .= '  ' . $rp . ' = inttoptr i64 ' . $ra . " to ptr\n";
                $rv = $this->ssa->allocReg();
                $site = $this->siteTraceArgs(0, $out);
                $out .= '  ' . $rv . ' = call i64 ' . $armSym . '(i64 ' . $ro . ', ptr ' . $rp . ', ' . $site . ")\n";
                $out .= '  store i64 ' . $rv . ', ptr ' . $res . "\n";
                $out .= '  br label %' . $endL . "\n";
                $out .= $nextL . ":\n";
                continue;
            }
            // $recv keeps its type (single class OR union), so emitMethodCall
            // dispatches monomorphically or via the runtime class_id switch.
            $call = new \Compile\Mir\MethodCall_($recv, $m, $this->packDynVariadicArgs($recv, (string)$m, $iv->args), $retT);
            $out .= $this->emitMethodCall($call);
            $out .= $this->boxToCell($retT);
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $nextL . ":\n";
        }
        // Undeclared method: __call('name', [args]) — single-class receiver only.
        $cls = $recv->type->class ?? '';
        if ($cls !== '' && isset($this->classes[$cls])
            && $this->resolveMethodClass($cls, '__call') !== '') {
            $elems = [];
            foreach ($iv->args as $a) { $elems[] = new \Compile\Mir\ArrayElement_(null, $a); }
            $argsArr = new \Compile\Mir\ArrayLit($elems, Type::vec(Type::cell()));
            $call = new \Compile\Mir\MethodCall_($recv, '__call', [$nameNode, $argsArr], Type::cell());
            $out .= $this->emitMethodCall($call);
            $out .= $this->boxToCell(Type::cell());
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        }
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $loaded = $this->ssa->allocReg();
        $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $loaded;
        $this->lastValueType = 'i64';
        if ($iv->type->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
        }
        return $out;
    }

    /** `$o->$name = v` — a write php refuses from this scope throws. */
    private function emitStoreDynProp(StoreDynProp_ $n): string
    {
        $chk = $this->dynPropDenyCheck($n->object, $n->name, '__set');
        return $chk === ''
            ? $this->emitStoreDynPropWrite($n)
            : $chk . $this->emitDynDeniedThrow($this->lastValue) . $this->emitStoreDynPropWrite($n);
    }

    private function emitStoreDynPropWrite(StoreDynProp_ $n): string
    {
        // Typed receiver: a runtime name matching a DECLARED property writes that
        // slot (with the full store semantics — readonly guard, rc retain, float
        // truncation, set hooks), falling back to the bag for an undeclared name.
        $cls = $n->object->type->class ?? '';
        if ($cls !== '' && isset($this->classes[$cls]) && !$this->isRebindableThis($n->object)) {
            $cd = $this->classes[$cls];
            return $this->emitStoreDynPropDispatch($n, $this->declaredPropTypes($cd), $cd);
        }
        // A UNION receiver: match the name against the atoms' declared properties;
        // each arm's StoreProperty_ dispatches the store on the runtime class_id
        // (emitUnionStoreProperty). WITHOUT this the classless bag path below reads
        // a scalar prop slot as a bag pointer → a wild write (segfault).
        if ($n->object->type->kind === Type::KIND_UNION) {
            $props = $this->unionPropTypes($n->object->type);
            if ($props !== []) { return $this->emitStoreDynPropDispatch($n, $props, null); }
        }
        // Classless / erased receiver: match the runtime name against EVERY class's
        // declared properties; each arm's StoreProperty dispatches on the object's
        // class_id (emitCellStoreProperty) to the real slot, with a stdClass bag
        // fallback for an undeclared name. WITHOUT this the removed bag path below
        // wrote slot 16 as a bag pointer on a fixed-slot object → a wild write.
        $bagCd = $this->classes['stdClass'] ?? null;
        if ($n->value->kind === Node::KIND_REF_CELL) {
            return $this->emitStoreDynPropDispatch($n, $this->allDeclaredPropTypes(), $bagCd);
        }
        return $this->emitErasedStoreDynPropDispatch($n, $this->allDeclaredPropTypes(), $bagCd);
    }

    /**
     * `$o->$name = v` on an ERASED receiver — the write twin of
     * {@see emitErasedDynPropDispatch}, and the second half of the T6 emission
     * peak (`PDOStatement::makeObject` is this shape).
     *
     * Object and value are evaluated ONCE up front — the general path could not,
     * because it re-emits both inside every name arm — and each arm is a call to
     * that property's shared writer instead of an inlined class_id switch.
     *
     * @param array<string, Type> $propTypes
     */
    private function emitErasedStoreDynPropDispatch(StoreDynProp_ $n, array $propTypes, ?ClassDef $bagCd): string
    {
        $this->rt->needsStrcmp = true;
        $out = $this->emitDynMemberKey($n->name);
        $keyP = $this->lastValue;
        $out .= $this->emitObjPtrOf($n->object);
        $objPtr = $this->lastValue;
        // The RHS is evaluated and retained HERE, once: only one arm runs, and
        // the retain depends on the value NODE and its type, which the shared
        // writer cannot see.
        //
        // ⚠ Through {@see emitBagStoreValue}, not `rcRetainByType` directly. One
        // hoisted value serves BOTH a fixed slot and the bag default, and the bag
        // needs the stronger discipline: a CELL / UNKNOWN value is copy-retained
        // by TAG ({@see byRefValueCopyRetainIr}), because `rcRetainByType` reads a
        // NaN-boxed word as an object pointer and takes no reference on a boxed
        // string. With the weaker retain the bag kept a BORROWED pointer into the
        // unserialize parser's own buffer: `$o->t` came back as `"8"`, the class
        // name length out of `O:8:"stdClass"`. Caught by `unser_object`.
        $out .= $this->emitBagStoreValue($n->value);
        $cellVal = $this->lastValue;
        $endL = $this->ssa->allocLabel('dynsp.end');
        // The write twin of the reader table in {@see emitErasedDynPropDispatch}.
        if (\count($propTypes) >= self::DYNF_TABLE_MIN) {
            $rows = [];
            foreach ($propTypes as $p => $pt) { $rows[(string)$p] = $this->cellPropertyWriteHelper((string)$p, '', false, false, true); }
            $out .= $this->dynPropTableProbe($keyP, $rows, 'dynsp');
            $fp = $this->lastValue;
            $out .= '  call void ' . $fp . '(ptr ' . $objPtr . ', i64 ' . $cellVal . ")\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $this->dynPropMissLabel . ":\n";
            $propTypes = [];
        }
        foreach ($propTypes as $p => $pt) {
            $hitL = $this->ssa->allocLabel('dynsp.hit');
            $nextL = $this->ssa->allocLabel('dynsp.next');
            $cmp = $this->ssa->allocReg();
            $out .= '  ' . $cmp . ' = call i32 @strcmp(ptr ' . $keyP . ', ptr ' . $this->litStr($p) . ")\n";
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
            $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
            $out .= $hitL . ":\n";
            $out .= '  call void ' . $this->cellPropertyWriteHelper($p, '', false, false, true)
                  . '(ptr ' . $objPtr . ', i64 ' . $cellVal . ")\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $nextL . ":\n";
        }
        if ($bagCd !== null && $bagCd->usesBag()) {
            // ⚠ The RUNTIME key, not an interned literal: the name is an
            // expression here, so {@see emitCellBagStoreByName} (which interns a
            // STATIC name) is the wrong tool. Same store as the general path's
            // default arm.
            $out .= $this->emitBagPtrByClassId($objPtr);
            $bagP = $this->bagPtrReg;
            $bg = $this->bagSlotReg;
            $nb = $this->ssa->allocReg();
            $out .= '  ' . $nb . ' = call ptr @__mir_bag_set_str(ptr ' . $bagP
                  . ', ptr ' . $keyP . ', i64 ' . $cellVal . ")\n";
            $out .= $this->emitReprStamp($nb, \Compile\MemoryAbi::ARRAY_REPR_CELL);
            $nbI = $this->ssa->allocReg();
            $out .= '  ' . $nbI . ' = ptrtoint ptr ' . $nb . " to i64\n";
            $out .= '  store i64 ' . $nbI . ', ptr ' . $bg . "\n";
        } elseif ($this->methodHolders('__set') !== []) {
            // An undeclared name on a class that overloads writes: php calls __set(name, value).
            $out .= $this->emitDynMagicSet($objPtr, $keyP, $cellVal);
        }
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $this->lastValue = $cellVal;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** The class that declares `$prop` on a receiver of type `$t` (first atom of a union that does), or ''. */
    private function dynStoreOwnerClass(Type $t, string $prop): string
    {
        $cands = [];
        if ($t->kind === Type::KIND_UNION) {
            foreach ($t->atoms as $atom) { $cands[] = $atom->class ?? ''; }
        } else {
            $cands[] = $t->class ?? '';
        }
        foreach ($cands as $c) {
            $cur = $c;
            while ($cur !== '' && isset($this->classes[$cur])) {
                if (isset($this->classes[$cur]->propertyTypes[$prop])) { return $cur; }
                $cur = $this->classes[$cur]->parent ?? '';
            }
        }
        return '';
    }

    /** `$o->$name = v` on a receiver with a known member set (a class or a union):
     *  strcmp the runtime name against each declared property and reuse the full
     *  property-store path (readonly guard, rc retain, float truncation, set
     *  hooks, union class_id dispatch) for the match; otherwise fall back to the
     *  dynamic bag ($bagCd) or drop. Only one arm runs, so re-emitting object/value
     *  per arm evaluates each exactly once at runtime.
     *  @param array<string, Type> $propTypes */
    private function emitStoreDynPropDispatch(StoreDynProp_ $n, array $propTypes, ?ClassDef $bagCd): string
    {
        $this->rt->needsStrcmp = true;
        $out = $this->emitDynMemberKey($n->name);
        $keyP = $this->lastValue;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $res . "\n";
        $endL = $this->ssa->allocLabel('dynsp.end');
        foreach ($propTypes as $p => $pt) {
            $hitL = $this->ssa->allocLabel('dynsp.hit');
            $nextL = $this->ssa->allocLabel('dynsp.next');
            $cmp = $this->ssa->allocReg();
            $out .= '  ' . $cmp . ' = call i32 @strcmp(ptr ' . $keyP . ', ptr ' . $this->litStr($p) . ")\n";
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
            $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
            $out .= $hitL . ":\n";
            // The name was a runtime value, so TypeCheck could not coerce the value to this
            // slot's declared scalar type; do it here, as it does for a static `$o->p = v`.
            $own = $this->dynStoreOwnerClass($n->object->type, $p);
            $dv = $own === '' || isset($this->classes[$own]->propHooks[$p]) ? $n->value
                : \Compile\Mir\Passes\TypeCheck::coerceScalar($n->value, $pt, 'Cannot assign string to property '
                    . $own . '::$' . $p . ' of type ' . $pt->toString());
            $sp = new \Compile\Mir\StoreProperty($n->object, $p, $dv, $pt);
            $out .= $this->emitStoreProperty($sp);
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $nextL . ":\n";
        }
        if ($bagCd !== null && $bagCd->usesBag()) {
            $out .= $this->emitObjPtrOf($n->object);
            $objPtr = $this->lastValue;
            $out .= $this->emitBagPtr($n->object, $objPtr, $bagCd->bagOffset());
            $bagP = $this->bagPtrReg;
            $bg = $this->bagSlotReg;
            $out .= $this->emitBagStoreValue($n->value);
            $val = $this->lastValue;
            $nb = $this->ssa->allocReg();
            $out .= '  ' . $nb . ' = call ptr @__mir_bag_set_str(ptr ' . $bagP
                  . ', ptr ' . $keyP . ', i64 ' . $val . ")\n";
        $out .= $this->emitReprStamp($nb, \Compile\MemoryAbi::ARRAY_REPR_CELL);
            $nbI = $this->ssa->allocReg();
            $out .= '  ' . $nbI . ' = ptrtoint ptr ' . $nb . " to i64\n";
            $out .= '  store i64 ' . $nbI . ', ptr ' . $bg . "\n";
            $out .= '  store i64 ' . $val . ', ptr ' . $res . "\n";
        } elseif ($this->methodHolders('__set') !== []) {
            $out .= $this->emitObjPtrOf($n->object);
            $objPtr = $this->lastValue;
            $out .= $this->emitBagStoreValue($n->value);
            $val = $this->lastValue;
            $out .= $this->emitDynMagicSet($objPtr, $keyP, $val);
            $out .= '  store i64 ' . $val . ', ptr ' . $res . "\n";
        }
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $loaded = $this->ssa->allocReg();
        $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $loaded;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * The name PHP must see for a class. A REIFIED generic specialization
     * (`Box$of$float`) reports its origin — `Box` — everywhere a name is
     * observable: `get_class()`, `::class`, var_dump. The spec name is an
     * internal artefact of the layout, never a PHP-visible identity.
     */
    private function displayClassName(string $cls): string
    {
        $cd = $this->classes[$cls] ?? null;
        if ($cd === null) { return $cls; }
        return $cd->display();
    }

    /**
     * `$obj::class` is `get_class($obj)`: an erased or polymorphic operand has no
     * single static class, so the name comes off the object's class_id exactly as
     * {@see biGetClass} reads it. Reading only the static type gave the empty
     * string for every `object` / `mixed` / `object|string` operand.
     */
    private function emitClassName(ClassName_ $n): string
    {
        return $this->biGetClass([$n->operand]);
    }

    private function emitIsset(Isset_ $n): string
    {
        $out = '';
        $acc = '1';
        $first = true;
        foreach ($n->targets as $t) {
            if ($t->kind === Node::KIND_DYN_PROP) { $this->dynIssetOnly = $t; }
            $out .= $this->emitIssetTarget($t);
            $this->dynIssetOnly = null;
            $cur = $this->lastValue;
            if ($first) { $acc = $cur; $first = false; continue; }
            $a = $this->ssa->allocReg();
            $out .= '  ' . $a . ' = and i64 ' . $acc . ', ' . $cur . "\n";
            $acc = $a;
        }
        $this->lastValue = $acc;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `isset($x->prop)` where `$x`'s class is erased and SOME class answers
     * `$prop` through __isset. Dispatch on class_id: a magic holder takes the
     * method, everything else takes the ordinary read-and-test-non-null path.
     *
     * Without this the erased receiver fell through to the generic read, which
     * (now that __get has an erased arm) would call __get instead of __isset —
     * php calls __isset, and the two are free to disagree.
     *
     * @param array<string,string> $magic
     */
    private function emitIssetMagicByClassId(PropertyAccess_ $pa, array $magic): string
    {
        $res = $this->ssa->allocReg();
        $out = '  ' . $res . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $res . "\n";
        $end = $this->ssa->allocLabel('ism.end');
        // An erased receiver may hold a scalar: nothing is set on one, and its word is no object.
        $k = $pa->object->type->kind;
        if ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN) {
            $out .= $this->emitNode($pa->object);
            $this->propQuietRead = $pa;
            $out .= $this->erasedRecvGuard($pa);
            $nul = \array_pop($this->erRecvNul) ?? '';
            \array_pop($this->erRecvSlot);
            $out .= $this->cellToPtr();
            $objPtr = $this->lastValue;
            $live = $this->ssa->allocLabel('ism.obj');
            $out .= '  br label %' . $live . "\n" . $nul . ":\n  br label %" . $end . "\n" . $live . ":\n";
        } else {
            $out .= $this->emitObjPtrOf($pa->object);
            $objPtr = $this->lastValue;
        }
        // A null receiver is not set, and reading its class_id is a wild load.
        $isnull = $this->ssa->allocReg();
        $out .= '  ' . $isnull . ' = icmp eq ptr ' . $objPtr . ", null\n";
        $live = $this->ssa->allocLabel('ism.live');
        $out .= '  br i1 ' . $isnull . ', label %' . $end . ', label %' . $live . "\n";
        $out .= $live . ":\n";
        $out .= $this->emitLoadClassId($objPtr);
        $cid = $this->classIdReg;
        $def = $this->ssa->allocLabel('ism.default');
        $switch = '  switch i64 ' . $cid . ', label %' . $def . " [\n";
        $bodies = '';
        foreach ($magic as $cname => $declCls) {
            $lbl = $this->ssa->allocLabel('ism.case');
            $switch .= '    i64 ' . (string)$this->classes[$cname]->classId . ', label %' . $lbl . "\n";
            $bodies .= $lbl . ":\n";
            $bodies .= $this->emitMagicCall($declCls, '__isset', $objPtr, $pa->property, null);
            $bodies .= $this->coerceToI64();
            $c = $this->ssa->allocReg();
            $bodies .= '  ' . $c . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
            $z = $this->ssa->allocReg();
            $bodies .= '  ' . $z . ' = zext i1 ' . $c . " to i64\n";
            $bodies .= '  store i64 ' . $z . ', ptr ' . $res . "\n";
            $bodies .= '  br label %' . $end . "\n";
        }
        $switch .= "  ]\n";
        $out .= $switch . $bodies . $def . ":\n";
        // Not a magic holder at runtime — the ordinary read, set iff the value is
        // neither a null pointer nor the boxed-NULL sentinel. Re-emitting the
        // receiver is safe: exactly one arm runs.
        $out .= $this->emitNode($pa);
        $out .= $this->coerceToI64();
        $rv = $this->lastValue;
        $nz = $this->ssa->allocReg();
        $out .= '  ' . $nz . ' = icmp ne i64 ' . $rv . ", 0\n";
        $nnul = $this->ssa->allocReg();
        $out .= '  ' . $nnul . ' = icmp ne i64 ' . $rv . ", -3659174697238528\n";
        $setc = $this->ssa->allocReg();
        $out .= '  ' . $setc . ' = and i1 ' . $nz . ', ' . $nnul . "\n";
        $setz = $this->ssa->allocReg();
        $out .= '  ' . $setz . ' = zext i1 ' . $setc . " to i64\n";
        $out .= '  store i64 ' . $setz . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $end . "\n";
        $out .= $end . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** Leave an i64 `0|1` in lastValue for whether `$t` is set. */
    /**
     * `isset($erased[$k])` — branch on the runtime tag, because the static type
     * says nothing. A STRING answers php's string-offset rule (the same
     * `__mir_str_offset_isset` the statically-typed arm calls); anything else
     * takes the array path through the VALIDATED {@see arrayPtrOrEmptyIr}, which
     * hands back the zero word for a non-array instead of a wild pointer.
     *
     * php answers false for a non-numeric offset on a string, which is what the
     * string arm does with a string key.
     */
    private function emitErasedIssetElem(\Compile\Mir\ArrayAccess_ $aa): string
    {
        $keyIsCell = $this->keyRidesCellChannel($aa->index);
        $keyBoxed = $this->keyNeedsBoxing($aa->index);
        $keyIsCell = $keyIsCell || $keyBoxed;
        $keyIsString = $aa->index->type->kind === Type::KIND_STRING
            || $aa->index->kind === Node::KIND_STRING_CONST;
        $out = '';
        $keyFirst = $this->keyBeforeBase($aa->array);
        if ($keyFirst) {
            $out .= $this->emitNode($aa->index);
            if ($keyBoxed) { $out .= $this->boxToCell($aa->index->type); }
            $out .= $keyIsString ? $this->coerceToPtr() : $this->coerceToI64();
            $key = $this->lastValue;
        }
        $out .= $this->emitNode($aa->array);
        $out .= $this->coerceToI64();
        $cv = $this->lastValue;
        if (!$keyFirst) {
            $out .= $this->emitNode($aa->index);
            if ($keyBoxed) { $out .= $this->boxToCell($aa->index->type); }
            $out .= $keyIsString ? $this->coerceToPtr() : $this->coerceToI64();
            $key = $this->lastValue;
        }

        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $isBox = $this->ssa->allocReg();
        $out .= '  ' . $isBox . ' = icmp ugt i64 ' . $cv . ", -4503599627370496\n";
        $ts = $this->ssa->allocReg();
        $out .= '  ' . $ts . ' = lshr i64 ' . $cv . ", 48\n";
        $nib = $this->ssa->allocReg();
        $out .= '  ' . $nib . ' = and i64 ' . $ts . ", 15\n";
        $isStrNib = $this->ssa->allocReg();
        $out .= '  ' . $isStrNib . ' = icmp eq i64 ' . $nib . ", 4\n";
        $isStr = $this->ssa->allocReg();
        $out .= '  ' . $isStr . ' = and i1 ' . $isBox . ', ' . $isStrNib . "\n";
        $strL = $this->ssa->allocLabel('iss.str');
        $arrL = $this->ssa->allocLabel('iss.arr');
        $endL = $this->ssa->allocLabel('iss.end');
        // An OBJECT subject answers through ArrayAccess::offsetExists, as the
        // erased READ calls offsetGet ({@see EmitLlvmArrays::erasedIndexCoreIr}):
        // without this arm `isset($m['k'])` / `$m['k'] ?? $d` on a `mixed` holding
        // an ArrayAccess object took the array path and answered false.
        if ($this->ifaceMethodHolders('ArrayAccess', 'offsetExists') !== []) {
            $keyCell = $key;
            if ($aa->index instanceof \Compile\Mir\IntConst && $aa->index->fromStr) {
                // folded for the ARRAY arm; the object arm gets the literal as written
                $out .= $this->emitNode(\Compile\Mir\IntConst::asWritten($aa->index));
                $out .= $this->coerceToPtr();
                $out .= $this->boxToCell(Type::string_());
                $keyCell = $this->lastValue;
            } elseif (!$keyIsCell) {
                $this->lastValue = $key;
                $this->lastValueType = $keyIsString ? 'ptr' : 'i64';
                $out .= $this->boxToCell($keyIsString ? Type::string_() : Type::int_());
                $keyCell = $this->lastValue;
            }
            $objL = $this->ssa->allocLabel('iss.obj');
            $notObjL = $this->ssa->allocLabel('iss.notobj');
            $isObjNib = $this->ssa->allocReg();
            $out .= '  ' . $isObjNib . ' = icmp eq i64 ' . $nib . ", 8\n";
            $isObj = $this->ssa->allocReg();
            $out .= '  ' . $isObj . ' = and i1 ' . $isBox . ', ' . $isObjNib . "\n";
            $out .= '  br i1 ' . $isObj . ', label %' . $objL . ', label %' . $notObjL . "\n";
            $out .= $objL . ":\n";
            $pm = $this->ssa->allocReg();
            $out .= '  ' . $pm . ' = and i64 ' . $cv . ", 281474976710655\n";
            $pp = $this->ssa->allocReg();
            $out .= '  ' . $pp . ' = inttoptr i64 ' . $pm . " to ptr\n";
            $out .= $this->emitErasedIfaceCall($pp, 'ArrayAccess', 'offsetExists', [$keyCell]);
            // A bool answer, raw or boxed: bit 0 either way.
            $ob = $this->ssa->allocReg();
            $out .= '  ' . $ob . ' = and i64 ' . $this->lastValue . ", 1\n";
            $out .= '  store i64 ' . $ob . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $notObjL . ":\n";
        }
        $out .= '  br i1 ' . $isStr . ', label %' . $strL . ', label %' . $arrL . "\n";

        $out .= $strL . ":\n";
        if ($keyIsString) {
            $out .= '  store i64 0, ptr ' . $slot . "\n";
        } else {
            $sp0 = $this->ssa->allocReg();
            $out .= '  ' . $sp0 . ' = and i64 ' . $cv . ", 281474976710655\n";
            $sp = $this->ssa->allocReg();
            $out .= '  ' . $sp . ' = inttoptr i64 ' . $sp0 . " to ptr\n";
            $ki = $key;
            if ($keyIsCell) {
                $this->rt->needsCellKey = true;
                $ki = $this->ssa->allocReg();
                $out .= '  ' . $ki . ' = call i64 @__mir_ckey_unbox_int(i64 ' . $key . ")\n";
            }
            $ok = $this->ssa->allocReg();
            $out .= '  ' . $ok . ' = call i1 @__mir_str_offset_isset(ptr ' . $sp
                  . ', i64 ' . $ki . ")\n";
            $okz = $this->ssa->allocReg();
            $out .= '  ' . $okz . ' = zext i1 ' . $ok . " to i64\n";
            $out .= '  store i64 ' . $okz . ', ptr ' . $slot . "\n";
        }
        $out .= '  br label %' . $endL . "\n";

        $out .= $arrL . ":\n";
        $out .= $this->arrayPtrOrEmptyIr($cv);
        $arr = $this->arrayPtrReg;
        $out .= $this->emitLookupWord($arr, $key, $keyIsCell, $keyIsString, $aa->index);
        // Absent and present-but-NULL are both unset; a RAW int buffer has no
        // NULL, its word may even equal the boxed one, so it answers by address.
        $out .= $this->lookupPresent($aa, $this->lastValue, true);
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n";

        $out .= $endL . ":\n";
        if ($keyIsCell || $keyIsString) {
            $out .= $this->keyTempRelease($aa->index, $key, $keyIsCell);
        }
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = load i64, ptr ' . $slot . "\n";
        $this->lastValue = $res;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * One probe of `$arr[$key]`: calls `__mir_array_lookup_{int,str,cell}` — the
     * address of the value word, or of the boxed-NULL miss word — and leaves the
     * LOADED word in lastValue. The word is the raw slot content, exactly what
     * `__mir_array_get_*` returns for a hit, and the boxed NULL for a miss.
     */
    private function emitLookupWord(string $arr, string $key, bool $keyIsCell, bool $keyIsString, Node $index): string
    {
        $p = $this->ssa->allocReg();
        if ($keyIsCell) {
            $this->rt->needsCellKey = true;
            $out = '  ' . $p . ' = call ptr @__mir_array_lookup_cell(ptr ' . $arr . ', i64 ' . $key . ")\n";
        } elseif ($keyIsString) {
            $out = '  ' . $p . ' = call ptr @__mir_array_lookup_str(ptr ' . $arr . ', ptr ' . $key . $this->litKeyHashArgs($index) . ")\n";
        } else {
            $out = '  ' . $p . ' = call ptr @__mir_array_lookup_int(ptr ' . $arr . ', i64 ' . $key . ")\n";
        }
        $w = $this->ssa->allocReg();
        $out .= '  ' . $w . ' = load i64, ptr ' . $p . "\n";
        $this->lookupAddr = $p;
        $this->lookupArr = $arr;
        $this->lastValue = $w;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `isset`/`??` presence of the last {@see emitLookupWord} probe into lastValue
     * (i64 0|1). A buffer that can hold boxed cells stores NULL as the boxed NULL
     * word, so the word is tested against it (a present NULL is unset). A RAW int
     * element is any i64 — its bits may even equal the boxed NULL — so there
     * presence is the ADDRESS: not the miss word. A buffer a by-ref / global
     * writer cellified under a static int claim says so in its element hint, which
     * is read at RUN TIME: CELL-hinted → the word test, anything else → the address.
     * (A null array answers the miss word either way.)
     */
    private function lookupPresent(\Compile\Mir\ArrayAccess_ $aa, string $word, bool $erased = false): string
    {
        $el = $aa->array->type->element;
        $nn = $this->ssa->allocReg();
        if ($erased || ($el !== null && $el->kind === Type::KIND_INT)) {
            $arr = $this->lookupArr;
            $isNull = $this->ssa->allocReg();
            $out = '  ' . $isNull . ' = icmp eq ptr ' . $arr . ", null\n";
            $fg = $this->ssa->allocReg();
            $out .= '  ' . $fg . ' = getelementptr inbounds i8, ptr ' . $arr . ', i64 ' . \Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n";
            $fs = $this->ssa->allocReg();
            $out .= '  ' . $fs . ' = select i1 ' . $isNull . ', ptr @' . \Compile\MemoryAbi::ARRAY_LOOKUP_MISS_SYMBOL . ', ptr ' . $fg . "\n";
            $fl = $this->ssa->allocReg();
            $out .= '  ' . $fl . ' = load i64, ptr ' . $fs . "\n";
            $hn = $this->ssa->allocReg();
            $out .= '  ' . $hn . ' = and i64 ' . $fl . ', ' . \Compile\MemoryAbi::ARRAY_ELEM_HINT_MASK . "\n";
            $isCell = $this->ssa->allocReg();
            // An erased subject can hold any buffer: only a RAW INT one needs the
            // address test, every other hint keeps the word test.
            $out .= '  ' . $isCell . ' = icmp ' . ($erased ? 'ne' : 'eq') . ' i64 ' . $hn . ', '
                  . ($erased ? \Compile\MemoryAbi::ARRAY_ELEM_HINT_INT : \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL) . "\n";
            $byAddr = $this->ssa->allocReg();
            $out .= '  ' . $byAddr . ' = icmp ne ptr ' . $this->lookupAddr . ', @' . \Compile\MemoryAbi::ARRAY_LOOKUP_MISS_SYMBOL . "\n";
            $byWord = $this->ssa->allocReg();
            $out .= '  ' . $byWord . ' = icmp ne i64 ' . $word . ', ' . \Compile\MemoryAbi::CELL_NULL . "\n";
            $out .= '  ' . $nn . ' = select i1 ' . $isCell . ', i1 ' . $byWord . ', i1 ' . $byAddr . "\n";
        } else {
            $out = '  ' . $nn . ' = icmp ne i64 ' . $word . ', ' . \Compile\MemoryAbi::CELL_NULL . "\n";
        }
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = zext i1 ' . $nn . " to i64\n";
        $this->lastValue = $z;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** An object-typed element may hold a boxed null (`['x' => null]` beside objects): the hidden local's null guard tests 0. */
    private function issetElemWord(Type $t): string
    {
        if ($t->kind !== Type::KIND_OBJ) { return ''; }
        $w = $this->lastValue;
        $n = $this->ssa->allocReg();
        $r = $this->ssa->allocReg();
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return '  ' . $n . ' = icmp eq i64 ' . $w . ', ' . (string)\Compile\MemoryAbi::CELL_NULL . "\n"
            . '  ' . $r . ' = select i1 ' . $n . ', i64 0, i64 ' . $w . "\n";
    }

    private function emitIssetTarget(Node $t): string
    {
        if ($t->kind === Node::KIND_DYN_PROP) { $this->dynQuietRead = $t; }
        if ($t->kind === Node::KIND_PROPERTY_ACCESS) { $this->propQuietRead = $t; }
        // `isset($map[$k]->p[$x])`: nothing behind a missing element is set. The element once
        // into a hidden local, its property's own isset guards the index below it.
        if ($t->kind === Node::KIND_ARRAY_ACCESS) {
            $spine = [];
            $b = $t;
            while ($b->kind === Node::KIND_ARRAY_ACCESS) { $spine[] = $b; $b = $b->array; }
            // SpillFreshBases parks a read base in a hidden local; here it is read once anyway.
            if ($b->kind === Node::KIND_STORE_LOCAL) { $b = $b->value; }
            if ($b->kind === Node::KIND_PROPERTY_ACCESS && $b->object->kind === Node::KIND_ARRAY_ACCESS) {
                $hn = '__isetr' . \str_replace('%', '', (string)$this->ssa->allocReg());
                $hs = $this->ssa->allocReg();
                $this->locals->slots[$hn] = $hs;
                $pre = $this->localVarSlot($hs);
                $pre .= $this->emitNode($b->object);
                $pre .= $this->coerceToI64();
                $pre .= $this->issetElemWord($b->object->type);
                $pre .= '  store i64 ' . $this->lastValue . ', ptr ' . $hs . "\n";
                $pa = new \Compile\Mir\PropertyAccess_(new \Compile\Mir\LoadLocal($hn, $b->object->type), $b->property, $b->type);
                $res = $this->ssa->allocReg();
                $pre .= '  ' . $res . " = alloca i64\n";
                $pre .= $this->emitIssetTarget($pa);
                $v0 = $this->lastValue;
                $pre .= '  store i64 ' . $v0 . ', ptr ' . $res . "\n";
                $bit = $this->ssa->allocReg();
                $pre .= '  ' . $bit . ' = icmp ne i64 ' . $v0 . ", 0\n";
                $setL = $this->ssa->allocLabel('isx.set');
                $endL = $this->ssa->allocLabel('isx.end');
                $pre .= '  br i1 ' . $bit . ', label %' . $setL . ', label %' . $endL . "\n" . $setL . ":\n";
                $cur = $pa;
                for ($si = \count($spine) - 1; $si >= 0; $si = $si - 1) {
                    $c = clone $spine[$si];
                    $c->array = $cur;
                    $cur = $c;
                }
                $pre .= $this->emitIssetTarget($cur);
                $pre .= $this->coerceToI64();
                $pre .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
                $pre .= '  br label %' . $endL . "\n" . $endL . ":\n";
                $rv = $this->ssa->allocReg();
                $pre .= '  ' . $rv . ' = load i64, ptr ' . $res . "\n";
                $this->lastValue = $rv;
                $this->lastValueType = 'i64';
                return $pre;
            }
        }
        if ($t->kind === Node::KIND_ARRAY_ACCESS) {
            $aa = $t;
            // `isset($obj[$k])` on an ArrayAccess object → `offsetExists()`.
            if ($aa->array->type->kind === Type::KIND_OBJ
                && $this->isArrayAccessClass($aa->array->type->class ?? '')) {
                $recv = $aa->array;
                // a typed property still unset holds null: php's isset over it is false, no Error
                $guard = $recv->kind === Node::KIND_STORE_LOCAL && \str_starts_with($recv->name, '__fb_')
                    && $recv->value->kind === Node::KIND_PROPERTY_ACCESS;
                $out = '';
                if ($guard) {
                    $out = $this->emitNode($recv) . $this->coerceToPtr();
                    $isNull = $this->ssa->allocReg();
                    $res = $this->ssa->allocReg();
                    $callL = $this->ssa->allocLabel('ie.call');
                    $endL = $this->ssa->allocLabel('ie.end');
                    $out .= '  ' . $res . " = alloca i64\n  store i64 0, ptr " . $res . "\n";
                    $out .= '  ' . $isNull . ' = icmp eq ptr ' . $this->lastValue . ", null\n";
                    $out .= '  br i1 ' . $isNull . ', label %' . $endL . ', label %' . $callL . "\n" . $callL . ":\n";
                    $recv = new \Compile\Mir\LoadLocal($recv->name, $recv->type);
                }
                $mc = new \Compile\Mir\MethodCall_($recv, 'offsetExists', [$this->keyAsWritten($aa->array, $aa->index)], Type::bool_());
                $out .= $this->emitMethodCall($mc);
                $out .= $this->coerceToI64();
                if ($guard) {
                    $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n  br label %" . $endL . "\n" . $endL . ":\n";
                    $lv = $this->ssa->allocReg();
                    $out .= '  ' . $lv . ' = load i64, ptr ' . $res . "\n";
                    $this->lastValue = $lv;
                    $this->lastValueType = 'i64';
                }
                $cmp = $this->ssa->allocReg();
                $out .= '  ' . $cmp . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
                $z = $this->ssa->allocReg();
                $out .= '  ' . $z . ' = zext i1 ' . $cmp . " to i64\n";
                $this->lastValue = $z;
                $this->lastValueType = 'i64';
                return $out;
            }
            // An ERASED base is not known to be an array, and the array path
            // below masks the word to a pointer and DEREFERENCES it. A
            // single-character string element — `$tokens[$j]` in symfony's
            // findClass(), where token_get_all yields bare `";"` strings between
            // the `[id, text, line]` triples — was read as an array header:
            // SIGSEGV, on main as much as here. Classify at runtime instead.
            if ($aa->array->type->kind === Type::KIND_CELL
                || $aa->array->type->kind === Type::KIND_UNKNOWN) {
                return $this->emitErasedIssetElem($aa);
            }
            if ($aa->array->type->kind !== Type::KIND_STRING) {
                $keyIsCell = $this->keyRidesCellChannel($aa->index);
                $keyIsString = $aa->index->type->kind === Type::KIND_STRING
                    || $aa->index->kind === Node::KIND_STRING_CONST;
                // php evaluates the key BEFORE it fetches a plain variable base:
                // `isset($a[f()])` where f() reassigns $a reads the new array.
                $keyFirst = $this->keyBeforeBase($aa->array);
                $out = '';
                if ($keyFirst) {
                    $out .= $this->emitNode($aa->index);
                    $out .= $keyIsString ? $this->coerceToPtr() : $this->coerceToI64();
                    $key = $this->lastValue;
                }
                $out .= $this->emitNode($aa->array);
                // A `mixed`/cell base (a json_decode value) — and an ERASED one,
                // which may hold the very same boxed word — carries the array
                // pointer NaN-boxed ({@see EmitLlvmArrays::arrayBaseToPtr}).
                $out .= $this->arrayBaseToPtr($aa->array->type);
                $arr = $this->lastValue;
                if (!$keyFirst) {
                    $out .= $this->emitNode($aa->index);
                    $out .= $keyIsString ? $this->coerceToPtr() : $this->coerceToI64();
                    $key = $this->lastValue;
                }
                $out .= $this->emitLookupWord($arr, $key, $keyIsCell, $keyIsString, $aa->index);
                $val = $this->lastValue;
                // PHP isset()/`??` treat a PRESENT-but-NULL value as unset, and the
                // lookup answers a MISS with the address of a boxed-NULL word, so
                // one compare against box_null answers both. A raw-valued array
                // never holds the NULL sentinel. `array_key_exists` keeps pure
                // presence (a different path).
                // The lookup is done with the key — drop a fresh one
                // ({@see EmitLlvm::keyTempRelease}); `isset($m["k" . $i])`
                // leaked exactly as the plain read did.
                if ($keyIsCell || $keyIsString) {
                    $out .= $this->keyTempRelease($aa->index, $key, $keyIsCell);
                }
                $out .= $this->lookupPresent($aa, $val);
                // the answer is a scalar: a fresh base (`isset(self::TABLE[$k])` builds the constant's
                // array per evaluation) is dropped here, as the plain read drops it — it leaked per call
                $set = $this->lastValue;
                $out .= $this->baseTempRelease($aa->array, $arr, true, Type::bool_());
                $this->lastValue = $set;
                $this->lastValueType = 'i64';
                return $out;
            }
            // String receiver: isset($s[$i]) — the binary-safe length lives in
            // the header (at ptr-16), NOT at ptr (that's the first data byte),
            // and a negative offset counts from the end — the helper does both.
            // Taken before the operands are emitted: a nested `??` in the index
            // must not see (or clear) this one's mode.
            $mode = $this->strOffsetCoalesce ? 'coalesce' : 'isset';
            $this->strOffsetCoalesce = false;
            $out = $this->emitStrOffsetBase($aa->array);
            $out .= $this->coerceToPtr();
            $arr = $this->lastValue;
            $out .= $this->emitNode($aa->index);
            $out .= $this->coerceStrOffset($aa->index, $mode);
            $idx = $this->lastValue;
            $ok = $this->ssa->allocReg();
            $out .= '  ' . $ok . ' = call i1 @__mir_str_offset_isset(ptr ' . $arr
                  . ', i64 ' . $idx . ")\n";
            $z = $this->ssa->allocReg();
            $out .= '  ' . $z . ' = zext i1 ' . $ok . " to i64\n";
            $this->lastValue = $z;
            $this->lastValueType = 'i64';
            return $out;
        }
        // Property overloading: `isset($obj->undeclaredProp)` on a class that
        // defines __isset routes through `$obj->__isset('name')`.
        if ($t->kind === Node::KIND_PROPERTY_ACCESS) {
            $ipa = $t;
            $icls = $ipa->object->type->class ?? '';
            if ($icls !== '' && isset($this->classes[$icls])
                && $this->classes[$icls]->propertyOffset($ipa->property) === -1) {
                $isCls = $this->resolveMethodClass($icls, '__isset');
                if ($isCls !== '') {
                    $out = $this->emitNode($ipa->object);
                    $out .= $this->coerceToPtr();
                    $out .= $this->emitMagicCall($isCls, '__isset', $this->lastValue, $ipa->property, null);
                    $out .= $this->coerceToI64();
                    $cmp = $this->ssa->allocReg();
                    $out .= '  ' . $cmp . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
                    $z = $this->ssa->allocReg();
                    $out .= '  ' . $z . ' = zext i1 ' . $cmp . " to i64\n";
                    $this->lastValue = $z; $this->lastValueType = 'i64';
                    return $out;
                }
            }
            // Same thing with the receiver's class ERASED — dispatch at runtime.
            // Gate on "not a KNOWN class", never on `=== ''`: the nullable
            // `type->class` reads as garbage under the native self-build, so the
            // string compare is false there while the isset is reliable.
            if (!isset($this->classes[$icls])) {
                $im = $this->magicPropHolders($ipa->property, '__isset');
                if ($im !== []) { return $this->emitIssetMagicByClassId($ipa, $im); }
            }
        }
        // Property / dynamic-property isset: reading the field derefs the
        // receiver, so `isset($n->x)` with a null `$n` faults. Guard the
        // receiver — a null one makes isset false without the deref. Only
        // when the receiver is a pure local (safe to re-emit in the live
        // branch). Result threads through a slot to avoid a phi predecessor
        // mismatch if the field read appends its own blocks.
        if (($t->kind === Node::KIND_PROPERTY_ACCESS || $t->kind === Node::KIND_DYN_PROP)) {
            if ($t->kind === Node::KIND_PROPERTY_ACCESS) {
                $objNode = $t->object;
            } elseif ($t->kind === Node::KIND_DYN_PROP) {
                $objNode = $t->object;
            } else {
                $objNode = $t;
            }
            // `isset($map[$k]->prop)`: a missing element is null, and isset() of anything behind a null is
            // false, never an error. Fetch the element ONCE into a hidden local, then take the local path.
            if ($t->kind === Node::KIND_PROPERTY_ACCESS && $objNode->kind === Node::KIND_ARRAY_ACCESS) {
                $hn = '__isetr' . \str_replace('%', '', (string)$this->ssa->allocReg());
                $hs = $this->ssa->allocReg();
                $this->locals->slots[$hn] = $hs;
                $pre = $this->localVarSlot($hs);
                $pre .= $this->emitNode($objNode);
                $pre .= $this->coerceToI64();
                $pre .= $this->issetElemWord($objNode->type);
                $pre .= '  store i64 ' . $this->lastValue . ', ptr ' . $hs . "\n";
                $hl = new \Compile\Mir\LoadLocal($hn, $objNode->type);
                return $pre . $this->emitIssetTarget(new \Compile\Mir\PropertyAccess_($hl, $t->property, $t->type));
            }
            // The same for `isset($objs[5]->$k)`: a missing element makes it false, quietly.
            if ($t->kind === Node::KIND_DYN_PROP && $objNode->kind === Node::KIND_ARRAY_ACCESS) {
                $hn = '__isetr' . \str_replace('%', '', (string)$this->ssa->allocReg());
                $hs = $this->ssa->allocReg();
                $this->locals->slots[$hn] = $hs;
                $pre = $this->localVarSlot($hs);
                $pre .= $this->emitNode($objNode);
                $pre .= $this->coerceToI64();
                $pre .= $this->issetElemWord($objNode->type);
                $pre .= '  store i64 ' . $this->lastValue . ', ptr ' . $hs . "\n";
                $dn = new \Compile\Mir\DynProp_(new \Compile\Mir\LoadLocal($hn, $objNode->type), $t->name, $t->type);
                if ($this->dynIssetOnly === $t) { $this->dynIssetOnly = $dn; }
                return $pre . $this->emitIssetTarget($dn);
            }
            if ($objNode->kind === Node::KIND_LOAD_LOCAL) {
                $rSlot = $this->ssa->allocReg();
                $out = '  ' . $rSlot . " = alloca i64\n";
                $out .= $this->emitNode($objNode);
                $out .= $this->coerceToPtr();
                $objPtr = $this->lastValue;
                $isnull = $this->ssa->allocReg();
                $out .= '  ' . $isnull . ' = icmp eq ptr ' . $objPtr . ", null\n";
                $lNull = $this->ssa->allocLabel('iss.null');
                $lRead = $this->ssa->allocLabel('iss.read');
                $lEnd = $this->ssa->allocLabel('iss.end');
                $out .= '  br i1 ' . $isnull . ', label %' . $lNull
                      . ', label %' . $lRead . "\n";
                $out .= $lRead . ":\n";
                // A ghost answers for its initialized self: before the slot is read.
                if ($t->kind === Node::KIND_PROPERTY_ACCESS) {
                    $out .= $this->emitLazyStoreGate($objPtr, $this->slotHolder($t->object, $t->property), $t->property,
                        $this->propertyOffsetOrNull($t->object, $t->property) ?? -1, '');
                }
                $out .= $this->emitNode($t);
                $out .= $this->coerceToI64();
                $rv = $this->lastValue;
                // Set iff non-null: a null POINTER is 0 (`?string`/`?obj`), a
                // null SCALAR is the boxed-NULL sentinel (`?int`/`?float`/`?bool`
                // ride a numeric cell). PHP isset() is false for either.
                $nz = $this->ssa->allocReg();
                $out .= '  ' . $nz . ' = icmp ne i64 ' . $rv . ", 0\n";
                $nnul = $this->ssa->allocReg();
                $out .= '  ' . $nnul . ' = icmp ne i64 ' . $rv . ", -3659174697238528\n";
                $setc = $this->ssa->allocReg();
                $out .= '  ' . $setc . ' = and i1 ' . $nz . ', ' . $nnul . "\n";
                // An uninitialized typed property is not set; once written, a
                // raw int / float / bool slot is set whatever it holds (0 is a value).
                if ($t->kind === Node::KIND_PROPERTY_ACCESS) {
                    $ih = $this->slotHolder($t->object, $t->property);
                    $ini = '';
                    if ($ih !== null && $ih->initChecked($t->property)) {
                        $ini = $this->emitInitTest($objPtr, $ih, $t->property,
                            $this->propertyOffsetOrNull($t->object, $t->property) ?? -1, '', $out);
                    }
                    $tk0 = $t->type->kind;
                    $raw = ($tk0 === Type::KIND_INT || $tk0 === Type::KIND_FLOAT || $tk0 === Type::KIND_BOOL)
                        && $ih !== null && $ih->propertyWidth($t->property) === 8
                        && !$this->cellPropBoxed($ih->propertyTypes[$t->property] ?? null, $ih->name, $t->property);
                    if ($raw) {
                        $setc = $ini !== '' ? $ini : 'true';
                    } elseif ($ini !== '') {
                        $both = $this->ssa->allocReg();
                        $out .= '  ' . $both . ' = and i1 ' . $setc . ', ' . $ini . "\n";
                        $setc = $both;
                    }
                }
                $setz = $this->ssa->allocReg();
                $out .= '  ' . $setz . ' = zext i1 ' . $setc . " to i64\n";
                $out .= '  store i64 ' . $setz . ', ptr ' . $rSlot . "\n";
                $out .= '  br label %' . $lEnd . "\n";
                $out .= $lNull . ":\n";
                $out .= '  store i64 0, ptr ' . $rSlot . "\n";
                $out .= '  br label %' . $lEnd . "\n";
                $out .= $lEnd . ":\n";
                $z = $this->ssa->allocReg();
                $out .= '  ' . $z . ' = load i64, ptr ' . $rSlot . "\n";
                $this->lastValue = $z;
                $this->lastValueType = 'i64';
                return $out;
            }
        }
        // Default (var / property): the i64 carrier is non-zero iff set.
        // A null was stored as 0; an unset var slot was zeroed. A CELL (or an
        // erased word that may hold one) carries null NaN-boxed, never as 0 —
        // `isset($m)` on a `mixed $m = null` answered true — so that sentinel
        // counts as unset too.
        $tk = $t->type->kind;
        // A name this call unbound with `unset()` is not set, whatever the
        // storage behind it still holds ({@see emitUnset}).
        if ($t->kind === Node::KIND_LOAD_LOCAL && isset($this->locals->unsetBound[$t->name])) {
            $b = $this->ssa->allocReg();
            $out = '  ' . $b . ' = load i64, ptr ' . $this->locals->unsetBound[$t->name] . "\n";
            $this->lastValue = $b;
            $this->lastValueType = 'i64';
            return $out;
        }
        // A raw INT / FLOAT / BOOL slot has no null to test for: 0, 0.0 and
        // false are VALUES, and php's isset() is true for all three. Comparing
        // the word against 0 — which is what every other kind needs, a null
        // pointer being 0 — answered `unset` for `$e = 0` and for
        // `static $a = 0`. A nullable `?int` rides a CELL, so KIND_INT here
        // really is non-nullable and the variable is set by construction.
        //
        // Except when this function `unset()`s the name: that zeroes the slot
        // ({@see emitUnset}) and the zero then means "not set" after all, which
        // is the one case a raw slot cannot tell apart. Those keep the test.
        if (($tk === Type::KIND_INT || $tk === Type::KIND_FLOAT || $tk === Type::KIND_BOOL)
            && $t->kind === Node::KIND_LOAD_LOCAL
            && !isset($this->locals->unsetNames[$t->name])) {
            $this->lastValue = '1';
            $this->lastValueType = 'i64';
            return '';
        }
        $out = $this->emitNode($t);
        $out .= $this->coerceToI64();
        $v = $this->lastValue;
        $cmp = $this->ssa->allocReg();
        $out .= '  ' . $cmp . ' = icmp ne i64 ' . $v . ", 0\n";
        if ($tk === Type::KIND_CELL || $tk === Type::KIND_UNKNOWN) {
            $nn = $this->ssa->allocReg();
            $out .= '  ' . $nn . ' = icmp ne i64 ' . $v . ', ' . (string)\Compile\MemoryAbi::CELL_NULL . "\n";
            $both = $this->ssa->allocReg();
            $out .= '  ' . $both . ' = and i1 ' . $cmp . ', ' . $nn . "\n";
            $cmp = $both;
        }
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = zext i1 ' . $cmp . " to i64\n";
        $this->lastValue = $z;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * The containers of nested unset target `$aa` (root first, the outer level last) that are erased, each class-tested
     * before the array walk runs (php's FETCH_DIM_UNSET, then UNSET_DIM on the outer one): an array goes on, null unsets
     * nothing (to `$endL`), an object walks the rest through offsetGet ({@see emitUnsetObjChain}; without ArrayAccess
     * classes php's "Cannot use object of type C as array"), a string / false / another scalar raises php's Error. ''
     * when no container is erased or a key is not side-effect free (each guard reads the levels again).
     */
    private function emitUnsetLevelGuards(\Compile\Mir\ArrayAccess_ $aa, string $endL): string
    {
        /** @var Node[] $conts */
        $conts = [];
        /** @var Node[] $keys */
        $keys = [];
        $node = $aa;
        $any = false;
        while ($node instanceof \Compile\Mir\ArrayAccess_) {
            $ik = $node->index->kind;
            if ($ik !== Node::KIND_LOAD_LOCAL && $ik !== Node::KIND_INT_CONST && $ik !== Node::KIND_STRING_CONST && !$this->isPreEvaluated($node->index)) { return ''; }
            $keys[] = $node->index;
            $conts[] = $node->array;
            $ck = $node->array->type->kind;
            $cc = $node->array->type->class ?? '';
            // php's ArrayObject / ArrayIterator answer their storage's element itself: the array walk below is theirs
            if ($ck === Type::KIND_OBJ && $cc !== '' && ($this->classIsA($cc, 'ArrayObject') || $this->classIsA($cc, 'ArrayIterator'))) { return ''; }
            if ($ck === Type::KIND_CELL || ($ck === Type::KIND_UNKNOWN && !($node->array instanceof \Compile\Mir\ArrayAccess_) && $this->reevaluableBase($node->array))
                || (($ck === Type::KIND_OBJ || $ck === Type::KIND_STRING) && $node !== $aa)) { $any = true; }
            $node = $node->array;
        }
        if (!$any) { return ''; }
        $conts = \array_reverse($conts);
        $keys = \array_reverse($keys);
        $n = \count($keys);
        $out = '';
        foreach ($conts as $i => $c) {
            $ck = $c->type->kind;
            if ($ck === Type::KIND_OBJ && $i < $n - 1) {
                // an object the front end typed, not the outer level: the rest goes through its offsetGet
                $out .= $this->emitUnsetObjChain($c, \array_slice($keys, $i));
                $out .= '  br label %' . $endL . "\n" . $this->ssa->allocLabel('nunset.dead') . ":\n";
                break;
            }
            if ($ck === Type::KIND_STRING && $i < $n - 1) {
                // a string the front end typed, not the outer level: an absent one unsets nothing, else php's Error
                $out .= $this->emitNode($c);
                $out .= $this->coerceToI64();
                $sNull = $this->ssa->allocReg();
                $sL = $this->ssa->allocLabel('nunset.str');
                $out .= '  ' . $sNull . ' = icmp eq i64 ' . $this->lastValue . ", 0\n";
                $out .= '  br i1 ' . $sNull . ', label %' . $endL . ', label %' . $sL . "\n" . $sL . ":\n";
                if ($this->unsetStrKeyConst($keys[$i])) {
                    $out .= $this->emitThrowIf('true', 'Error', $this->unsetStrFetchMsg($keys[$i]));
                } else {
                    $out .= $this->emitUnsetStrFetchRt('true', $keys[$i]);
                }
                $out .= '  br label %' . $endL . "\n" . $this->ssa->allocLabel('nunset.dead') . ":\n";
                break;
            }
            if ($ck !== Type::KIND_CELL && !($ck === Type::KIND_UNKNOWN && !($c instanceof \Compile\Mir\ArrayAccess_) && $this->reevaluableBase($c))) { continue; }
            $out .= $this->emitNode($c);
            $out .= $this->coerceToI64();
            $v = $this->lastValue;
            $out .= $this->cellTagIr($v);
            $tag = $this->cellTagReg;
            $isArr = $this->ssa->allocReg();
            $arrL = $this->ssa->allocLabel('nunset.arr');
            $chkL = $this->ssa->allocLabel('nunset.chk');
            $out .= '  ' . $isArr . ' = icmp eq i64 ' . $tag . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_ARRAY . "\n";
            $out .= '  br i1 ' . $isArr . ', label %' . $arrL . ', label %' . $chkL . "\n" . $chkL . ":\n";
            $isNull = $this->ssa->allocReg();
            $errL = $this->ssa->allocLabel('nunset.err');
            $out .= '  ' . $isNull . ' = icmp eq i64 ' . $v . ', ' . (string)\Compile\MemoryAbi::CELL_NULL . "\n";
            $out .= '  br i1 ' . $isNull . ', label %' . $endL . ', label %' . $errL . "\n" . $errL . ":\n";
            $isObj = $this->ssa->allocReg();
            $out .= '  ' . $isObj . ' = icmp eq i64 ' . $tag . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_OBJ . "\n";
            if ($this->moduleHasArrayAccess()) {
                $objL = $this->ssa->allocLabel('nunset.obj');
                $scL = $this->ssa->allocLabel('nunset.scalar');
                $out .= '  br i1 ' . $isObj . ', label %' . $objL . ', label %' . $scL . "\n" . $objL . ":\n";
                $out .= $this->emitUnsetObjChain($c, \array_slice($keys, $i));
                $out .= '  br label %' . $endL . "\n" . $scL . ":\n";
            } else {
                $out .= $this->emitThrowIfClassMsg($isObj, $c, 'Cannot use object of type ', ' as array', []);
            }
            $isStr = $this->ssa->allocReg();
            $out .= '  ' . $isStr . ' = icmp eq i64 ' . $tag . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_PTR . "\n";
            if ($i === $n - 1 || $this->unsetStrKeyConst($keys[$i])) {
                $out .= $this->emitThrowIf($isStr, 'Error', $i === $n - 1 ? 'Cannot unset string offsets' : $this->unsetStrFetchMsg($keys[$i]));
            } else {
                $out .= $this->emitUnsetStrFetchRt($isStr, $keys[$i]);
            }
            $isFalse = $this->ssa->allocReg();
            $out .= '  ' . $isFalse . ' = icmp eq i64 ' . $v . ', ' . (string)\Compile\MemoryAbi::cellHeader(\Compile\MemoryAbi::CELL_TAG_BOOL) . "\n";
            $out .= $this->emitThrowIf($isFalse, 'Error', 'Automatic conversion of false to array is deprecated');
            $out .= $this->emitThrowIf('true', 'Error', 'Cannot unset offset in a non-array variable');
            $out .= '  br label %' . $endL . "\n" . $arrL . ":\n";
        }
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /** The message of a string container fetched with key `$key` is known at compile time: a constant, or an int. */
    private function unsetStrKeyConst(Node $key): bool
    {
        $k = $key->type->kind;
        return $key instanceof \Compile\Mir\StringConst || $key instanceof \Compile\Mir\IntConst
            || ($k !== Type::KIND_STRING && $k !== Type::KIND_CELL);
    }

    /**
     * When `$isStr`: php's Error for a string fetched with the run-time string / cell key `$key` ({@see unsetStrFetchMsg}):
     * an int (cell) or an integer-led string "Cannot use string offset as an array", any other string "Cannot unset
     * string offsets" (`@__mir_str_int_lead`). ponytail: a float / bool / null cell key raises the first, without php's
     * "String offset cast occurred" warning (as native)
     */
    private function emitUnsetStrFetchRt(string $isStr, Node $key): string
    {
        $this->libcExtra['__mir_str_int_lead'] = self::strIntLeadIr();
        $strL = $this->ssa->allocLabel('nunset.skey');
        $goL = $this->ssa->allocLabel('nunset.sgo');
        $out = '  br i1 ' . $isStr . ', label %' . $strL . ', label %' . $goL . "\n" . $strL . ":\n";
        $out .= $this->emitNode($key);
        $out .= $this->coerceToI64();
        $kv = $this->lastValue;
        $scanL = $this->ssa->allocLabel('nunset.sscan');
        $arrL = $this->ssa->allocLabel('nunset.sarr');
        if ($key->type->kind === Type::KIND_CELL) {
            $out .= $this->cellTagIr($kv);
            $ks = $this->ssa->allocReg();
            $out .= '  ' . $ks . ' = icmp eq i64 ' . $this->cellTagReg . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_PTR . "\n";
            $out .= '  br i1 ' . $ks . ', label %' . $scanL . ', label %' . $arrL . "\n" . $scanL . ":\n";
            $pl = $this->ssa->allocReg();
            $out .= '  ' . $pl . ' = and i64 ' . $kv . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
            $kv = $pl;
        } else {
            $out .= '  br label %' . $scanL . "\n" . $scanL . ":\n";
        }
        $kp = $this->ssa->allocReg();
        $out .= '  ' . $kp . ' = inttoptr i64 ' . $kv . " to ptr\n";
        $lead = $this->ssa->allocReg();
        $out .= '  ' . $lead . ' = call i1 @__mir_str_int_lead(ptr ' . $kp . ")\n";
        $out .= $this->emitThrowIf($lead, 'Error', 'Cannot use string offset as an array');
        $out .= $this->emitThrowIf('true', 'Error', 'Cannot unset string offsets');
        $out .= '  br label %' . $arrL . "\n" . $arrL . ":\n";
        $out .= $this->emitThrowIf('true', 'Error', 'Cannot use string offset as an array');
        $out .= '  br label %' . $goL . "\n" . $goL . ":\n";
        return $out;
    }

    /**
     * `i1 @__mir_str_int_lead(ptr s)`: the NUL-terminated `s` reads as an integer, garbage after it allowed ({@see intLeadRe}):
     * optional whitespace, a sign, digits within int64, not followed by `.digit` or an exponent.
     */
    private static function strIntLeadIr(): string
    {
        return "define i1 @__mir_str_int_lead(ptr %s) {\nentry:\n  br label %ws\n"
            . "ws:\n  %p = phi ptr [ %s, %entry ], [ %p1, %wsn ]\n  %c = load i8, ptr %p\n"
            . "  %w1 = icmp eq i8 %c, 32\n  %w2 = icmp eq i8 %c, 9\n  %w3 = icmp eq i8 %c, 10\n  %w4 = icmp eq i8 %c, 13\n  %w5 = icmp eq i8 %c, 11\n  %w6 = icmp eq i8 %c, 12\n"
            . "  %o1 = or i1 %w1, %w2\n  %o2 = or i1 %w3, %w4\n  %o3 = or i1 %w5, %w6\n  %o4 = or i1 %o1, %o2\n  %isws = or i1 %o4, %o3\n"
            . "  br i1 %isws, label %wsn, label %sign\nwsn:\n  %p1 = getelementptr inbounds i8, ptr %p, i64 1\n  br label %ws\n"
            . "sign:\n  %isp = icmp eq i8 %c, 43\n  %ism = icmp eq i8 %c, 45\n  %iss = or i1 %isp, %ism\n  %ps = getelementptr inbounds i8, ptr %p, i64 1\n"
            . "  %d0 = select i1 %iss, ptr %ps, ptr %p\n  br label %dig\n"
            . "dig:\n  %q = phi ptr [ %d0, %sign ], [ %q1, %acc ]\n  %v = phi i64 [ 0, %sign ], [ %v2, %acc ]\n  %n = phi i64 [ 0, %sign ], [ %n1, %acc ]\n"
            . "  %dc = load i8, ptr %q\n  %ge0 = icmp uge i8 %dc, 48\n  %le9 = icmp ule i8 %dc, 57\n  %isd = and i1 %ge0, %le9\n  br i1 %isd, label %acc, label %end\n"
            . "acc:\n  %big = icmp ugt i64 %v, 922337203685477580\n  %dz = zext i8 %dc to i64\n  %dd = sub i64 %dz, 48\n  %v10 = mul i64 %v, 10\n  %v2 = add i64 %v10, %dd\n"
            . "  %neg = icmp slt i64 %v2, 0\n  %bad = or i1 %big, %neg\n  %q1 = getelementptr inbounds i8, ptr %q, i64 1\n  %n1 = add i64 %n, 1\n  br i1 %bad, label %no, label %dig\n"
            . "end:\n  %none = icmp eq i64 %n, 0\n  br i1 %none, label %no, label %tail\n"
            . "tail:\n  %q2 = getelementptr inbounds i8, ptr %q, i64 1\n  %isdot = icmp eq i8 %dc, 46\n  br i1 %isdot, label %dot, label %e0\n"
            . "dot:\n  %c2 = load i8, ptr %q2\n  %g2 = icmp uge i8 %c2, 48\n  %l2 = icmp ule i8 %c2, 57\n  %f2 = and i1 %g2, %l2\n  br i1 %f2, label %no, label %yes\n"
            . "e0:\n  %ise = icmp eq i8 %dc, 101\n  %isE = icmp eq i8 %dc, 69\n  %iee = or i1 %ise, %isE\n  br i1 %iee, label %ex, label %yes\n"
            . "ex:\n  %c3 = load i8, ptr %q2\n  %s3p = icmp eq i8 %c3, 43\n  %s3m = icmp eq i8 %c3, 45\n  %s3 = or i1 %s3p, %s3m\n  br i1 %s3, label %exs, label %exd\n"
            . "exs:\n  %q3 = getelementptr inbounds i8, ptr %q, i64 2\n  %c4 = load i8, ptr %q3\n  %g4 = icmp uge i8 %c4, 48\n  %l4 = icmp ule i8 %c4, 57\n  %f4 = and i1 %g4, %l4\n  br i1 %f4, label %no, label %yes\n"
            . "exd:\n  %g3 = icmp uge i8 %c3, 48\n  %l3 = icmp ule i8 %c3, 57\n  %f3 = and i1 %g3, %l3\n  br i1 %f3, label %no, label %yes\n"
            . "yes:\n  ret i1 true\nno:\n  ret i1 false\n}";
    }

    /**
     * php's Error for a string an unset fetches constant / int key `$key` from (zend_check_string_offset): an integer or
     * integer-led key "Cannot use string offset as an array", any other "Cannot unset string offsets".
     */
    private function unsetStrFetchMsg(Node $key): string
    {
        if ($key instanceof \Compile\Mir\StringConst && \preg_match(self::intLeadRe(), $key->value) !== 1) {
            return 'Cannot unset string offsets';
        }
        return 'Cannot use string offset as an array';
    }

    /** A string php reads as an integer, garbage after it allowed (`_is_numeric_string_ex` answering IS_LONG). */
    private static function intLeadRe(): string { return '/^[ \t\n\r\v\f]*[+-]?0*(?:[0-9]{1,18}|[0-8][0-9]{18}|9[01][0-9]{17}|92[01][0-9]{16}|922[0-2][0-9]{15}|9223[0-2][0-9]{14}|92233[0-6][0-9]{13}|922337[01][0-9]{12}|9223372[0-9]{12})(?![0-9]|\.[0-9]|[eE][+-]?[0-9])/'; }

    /**
     * `unset($o[k1]…[kn])` with `$root` holding an object (php's FETCH_DIM_UNSET chain): each level but the last is the
     * container's offsetGet, which must answer an object (php notices "Indirect modification of overloaded element of
     * C has no effect" and unsets in a temporary: our rule, it throws); the last level is offsetUnset. A container that
     * is not an ArrayAccess raises "Cannot use object of type C as array".
     * @param Node[] $keys outermost first
     */
    private function emitUnsetObjChain(Node $root, array $keys): string
    {
        $out = '';
        $recv = $root;
        /** @var string[] $held */
        $held = [];
        $last = \count($keys) - 1;
        foreach ($keys as $i => $k) {
            $out .= $this->emitNode(new \Compile\Mir\Instanceof_($recv, 'ArrayAccess'));
            $out .= $this->coerceToI64();
            $notAa = $this->ssa->allocReg();
            $out .= '  ' . $notAa . ' = icmp eq i64 ' . $this->lastValue . ", 0\n";
            $out .= $this->emitThrowIfClassMsg($notAa, $recv, 'Cannot use object of type ', ' as array', $held);
            if ($i === $last) {
                $out .= $this->emitMethodCall(new \Compile\Mir\MethodCall_($recv, 'offsetUnset', [\Compile\Mir\IntConst::asWritten($k)], Type::void()));
                break;
            }
            $hname = '__nug' . \str_replace('%', '', (string)$this->ssa->allocReg());
            $hslot = $this->ssa->allocReg();
            $this->locals->slots[$hname] = $hslot;
            $out .= $this->localVarSlot($hslot);
            $out .= $this->emitMethodCall(new \Compile\Mir\MethodCall_($recv, 'offsetGet', [\Compile\Mir\IntConst::asWritten($k)], Type::cell()));
            $out .= $this->coerceToI64();
            $v = $this->lastValue;
            $out .= '  store i64 ' . $v . ', ptr ' . $hslot . "\n";
            $out .= $this->cellTagIr($v);
            $notObj = $this->ssa->allocReg();
            $out .= '  ' . $notObj . ' = icmp ne i64 ' . $this->cellTagReg . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_OBJ . "\n";
            $held[] = $hslot;
            $out .= $this->emitThrowIfClassMsg($notObj, $recv, 'Indirect modification of overloaded element of ', ' has no effect', $held);
            $recv = new \Compile\Mir\LoadLocal($hname, Type::cell());
        }
        foreach ($held as $hs) {
            $hv = $this->ssa->allocReg();
            $out .= '  ' . $hv . ' = load i64, ptr ' . $hs . "\n" . $this->rcReleaseReg($hv, 'cell');
        }
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * Throw `Error($head . get_class($obj) . $tail)` when `$cond`; the cells in the `$held` slots are released first.
     * @param string[] $held
     */
    private function emitThrowIfClassMsg(string $cond, Node $obj, string $head, string $tail, array $held): string
    {
        $thr = $this->ssa->allocLabel('nunset.throw');
        $ok = $this->ssa->allocLabel('nunset.ok');
        $out = '  br i1 ' . $cond . ', label %' . $thr . ', label %' . $ok . "\n" . $thr . ":\n";
        // the message first (it names a held container's class), then the held cells go, then the throw
        // ponytail: the message string is not released (a cold throw path)
        $mname = '__num' . \str_replace('%', '', (string)$this->ssa->allocReg());
        $mslot = $this->ssa->allocReg();
        $this->locals->slots[$mname] = $mslot;
        $out .= $this->localVarSlot($mslot);
        $out .= $this->emitNode(new \Compile\Mir\Concat(new \Compile\Mir\Concat(new \Compile\Mir\StringConst($head, Type::string_()),
            new \Compile\Mir\Call('get_class', [$obj], Type::string_())), new \Compile\Mir\StringConst($tail, Type::string_())));
        $out .= $this->coerceToI64();
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $mslot . "\n";
        foreach ($held as $hs) {
            $hv = $this->ssa->allocReg();
            $out .= '  ' . $hv . ' = load i64, ptr ' . $hs . "\n" . $this->rcReleaseReg($hv, 'cell');
        }
        $out .= $this->emitNode(new \Compile\Mir\Throw_(new \Compile\Mir\NewObj('Error', [
            new \Compile\Mir\LoadLocal($mname, Type::string_()), new \Compile\Mir\IntConst(0, Type::int_()), new \Compile\Mir\NullConst(Type::obj('Throwable')),
        ], Type::obj('Error')), Type::void()));
        $out .= '  br label %' . $ok . "\n" . $ok . ":\n";
        return $out;
    }

    /**
     * php warns "Undefined property" and reads null; here a plain read throws. `$keyP` is the runtime name of a
     * `$o->$name` read, '' for the static `$prop`.
     */
    private function emitUndefinedProp(string $objPtr, string $prop, string $keyP = ''): string
    {
        $lastV = $this->lastValue;
        $lastT = $this->lastValueType;
        $out = '';
        $tail = new \Compile\Mir\StringConst('::$' . $prop, Type::string_());
        // boxed, so get_class asks the object rather than a static class
        $box = $this->ssa->allocReg();
        $out .= '  ' . $box . ' = call i64 @__manticore_box_object(ptr ' . $objPtr . ")\n";
        $this->rt->needsTagged = true;
        $slots = [$box => Type::cell()];
        if ($keyP !== '') { $slots[$keyP] = Type::string_(); }
        /** @var Node[] $loads */
        $loads = [];
        foreach ($slots as $reg => $type) {
            $name = '__undef' . \str_replace('%', '', (string)$this->ssa->allocReg());
            $slot = $this->ssa->allocReg();
            $this->locals->slots[$name] = $slot;
            $out .= $this->localVarSlot($slot);
            $w = $reg;
            if ($reg === $keyP) {
                $w = $this->ssa->allocReg();
                $out .= '  ' . $w . ' = ptrtoint ptr ' . $reg . " to i64\n";
            }
            $out .= '  store i64 ' . $w . ', ptr ' . $slot . "\n";
            $loads[] = new \Compile\Mir\LoadLocal($name, $type);
        }
        $msg = new \Compile\Mir\Concat(new \Compile\Mir\Concat(new \Compile\Mir\StringConst('Undefined property: ', Type::string_()),
            new \Compile\Mir\Call('get_class', [$loads[0]], Type::string_())), $tail);
        if ($keyP !== '') { $msg = new \Compile\Mir\Concat($msg, $loads[1]); }
        $out .= $this->emitNode(new \Compile\Mir\Throw_(new \Compile\Mir\NewObj('Error', [
            $msg, new \Compile\Mir\IntConst(0, Type::int_()), new \Compile\Mir\NullConst(Type::obj('Throwable')),
        ], Type::obj('Error')), Type::void()));
        $this->lastValue = $lastV;
        $this->lastValueType = $lastT;
        return $out;
    }

    private function emitUnset(Unset_ $n): string
    {
        $out = '';
        foreach ($n->targets as $t) {
            if ($t->kind === Node::KIND_LOAD_LOCAL) {
                $name = $t->name;
                // A local's own value is released by the `drop` OwnershipFlow put
                // ahead of this unset wherever the slot OWNS it (a borrowed local
                // releases nothing: `$sel = $bag->one; unset($sel);` must not run
                // the destructor while the bag still holds the object); the slot
                // is zeroed below.
                // `unset($ref)` where `$ref = &$x` breaks THAT BINDING and
                // nothing else — php leaves `$x` untouched. Here the alias
                // shares `$x`'s slot ({@see emitRefAlias}), so zeroing it wiped
                // the source: `$ref = &$bag; $ref[$k] = $v; unset($ref);` in a
                // loop stored 0 into `$bag` every iteration and the array read
                // back empty. Hand the name its own slot back (or none), release
                // nothing — an alias never owned the value.
                if (isset($this->locals->aliasLocals[$name])) {
                    $prev = $this->locals->aliasLocals[$name];
                    unset($this->locals->aliasLocals[$name]);
                    if ($prev !== '') {
                        $this->locals->slots[$name] = $prev;
                    } else {
                        unset($this->locals->slots[$name]);
                    }
                    // A boxed name gave its box back when it was rebound
                    // ({@see emitRefAlias}), so the slot it returns to points at
                    // nothing it owns: after unset it is a new variable, in a
                    // new box.
                    if ($prev !== '' && isset($this->locals->ownedBoxes[$name])) {
                        $init = $this->ownedBoxFlavor($name) === 'cell'
                            ? (string)\Compile\MemoryAbi::CELL_NULL : '0';
                        $nb = $this->ssa->allocReg();
                        $out .= '  ' . $nb . ' = call ptr @__mir_ref_new(i64 ' . $init . ")\n";
                        $nbi = $this->ssa->allocReg();
                        $out .= '  ' . $nbi . ' = ptrtoint ptr ' . $nb . " to i64\n";
                        $out .= '  store i64 ' . $nbi . ', ptr ' . $prev . "\n";
                        $out .= '  store ptr ' . $nb . ', ptr ' . $this->locals->ownedBoxes[$name] . "\n";
                    }
                    continue;
                }
                // `unset($v)` where a STORABLE reference was taken to `$v`
                // (`[&$v]`, {@see EmitLlvmModule::emitRefCellBoxes}): the slot
                // holds the address of `$v`'s BOX, not its value. Zeroing it made
                // the next `$v = …` write through address 0 and trapped. php's
                // unset breaks the BINDING and nothing else — the name detaches,
                // every earlier holder keeps the box and what is in it — so the
                // name is handed a FRESH box holding null. That is also what
                // makes the deepclone idiom work: `$values[$k] = &$value;
                // unset($value);` inside a foreach relies on each iteration's
                // `&$value` being a new variable, not the one the array now
                // holds. The frame gives back its count on the old box — the
                // last holder drops the value, as php's unset of the last
                // binding does — and owns the new one from here on.
                if (isset($this->locals->refLocals[$name])
                    && isset($this->locals->slots[$name])
                    && ($this->locals->refParamTypes[$name] ?? null) !== null
                    && $this->locals->refParamTypes[$name]->kind === Type::KIND_CELL) {
                    $owned = isset($this->locals->ownedBoxes[$name]);
                    if ($owned) {
                        $out .= $this->ownedBoxReleaseIr($name, false);
                    }
                    // `$v = &$a[$k]; unset($v);` — the frame's count on the
                    // ELEMENT's box goes too, now, not at the frame's exit: held
                    // until then it kept the element a shared reference, and a
                    // copy of `$a` aliased it (#548).
                    if (isset($this->locals->elemRefBoxes[$name])) {
                        $eo = $this->locals->elemRefBoxes[$name];
                        $eb = $this->ssa->allocReg();
                        $out .= '  ' . $eb . ' = load ptr, ptr ' . $eo . "\n";
                        $out .= '  call void @__mir_ref_release(ptr ' . $eb . ")\n";
                        $out .= '  store ptr null, ptr ' . $eo . "\n";
                    }
                    $nb = $this->ssa->allocReg();
                    $out .= '  ' . $nb . ' = call ptr @__mir_ref_new(i64 '
                          . (string)\Compile\MemoryAbi::CELL_NULL . ")\n";
                    $nbi = $this->ssa->allocReg();
                    $out .= '  ' . $nbi . ' = ptrtoint ptr ' . $nb . " to i64\n";
                    $out .= '  store i64 ' . $nbi . ', ptr ' . $this->locals->slots[$name] . "\n";
                    // The fresh box needs an owner: the frame's own box slot, or
                    // for an element reference the element-box slot just
                    // emptied — that slot is released at a rebind and at frame
                    // exit, so the new variable's box goes with it. Without one
                    // the box leaked once per unset (hidden at -O2 only while
                    // LLVM could delete an unread malloc).
                    if ($owned) {
                        $out .= '  store ptr ' . $nb . ', ptr ' . $this->locals->ownedBoxes[$name] . "\n";
                    } elseif (isset($this->locals->elemRefBoxes[$name])) {
                        $out .= '  store ptr ' . $nb . ', ptr ' . $this->locals->elemRefBoxes[$name] . "\n";
                    }
                    continue;
                }
                // A RAW by-ref name (param, `$r = &$this->p`) holds an ADDRESS it
                // does not own: unset breaks the binding, the name is a fresh local.
                if (isset($this->locals->refLocals[$name]) && isset($this->locals->slots[$name])) {
                    $fresh = $this->ssa->allocReg();
                    $out .= '  ' . $fresh . " = alloca i64\n";
                    $out .= '  store i64 0, ptr ' . $fresh . "\n";
                    $this->locals->slots[$name] = $fresh;
                    unset($this->locals->refLocals[$name], $this->locals->refParamTypes[$name]);
                    continue;
                }
                $flavor = $this->discardReleaseFlavor($t->type);
                // A global-backed name — a `static` local, a `global $x`, a
                // superglobal — is a BINDING to storage the call does not own.
                // php's unset() breaks that binding and leaves the storage:
                // `static $n = 0; … unset($n);` keeps the value, and the next
                // call resumes from it (measured: php answers 1,-2,3,4 where we
                // answered 1,0,1,0 — the release + `store 0` below destroyed the
                // very thing `static` exists to keep). Only the frame's own flag
                // moves; `isset()` reads it, since the cell still holds a value.
                if (isset($this->locals->unsetBound[$name])) {
                    $out .= '  store i64 0, ptr ' . $this->locals->unsetBound[$name] . "\n";
                    continue;
                }
                if (isset($this->locals->globalBacked[$name])) {
                    $cell = $this->locals->globalBacked[$name];
                    // A module cell releases at the DECL's flavor
                    // ({@see EmitLlvmLocals::globalCellOwnIr}), never at this
                    // LOAD's: `static $v = ''; if ($c) { $v = new O; } else {
                    // unset($v); }` typed the load `string` on a call whose cell
                    // held the object of the call before.
                    if (!$this->isGlobalsViewName($name)) {
                        $dt = $this->locals->globalBackedType[$name] ?? null;
                        $flavor = $dt === null ? '' : $this->discardReleaseFlavor($dt);
                    } else {
                        // A $GLOBALS-viewed slot holds the value BOXED ({@see boxForViewSlot}).
                        $flavor = 'cell';
                    }
                    if ($flavor !== '') { $out .= $this->rcReleaseSlot($cell, $flavor); }
                    $out .= '  store i64 0, ptr ' . $cell . "\n";
                } elseif (isset($this->locals->slots[$name])) {
                    // OwnershipFlow put a `drop` ahead of this unset where the
                    // slot is owned; the zeroing below is all that is left.
                    $out .= '  store i64 0, ptr ' . $this->locals->slots[$name] . "\n";
                }
            }
            if ($t->kind === Node::KIND_ARRAY_ACCESS) {
                $aa = $t;
                // A nested unset whose levels are ERASED: each container is class-tested first
                // ({@see emitUnsetLevelGuards}); the array walk below took an object / a scalar for a buffer header
                // (SIGSEGV) and vivified past a null.
                $nEndL = '';
                $peMark = \count($this->preEvalNodes);
                $peRel = '';
                if ($aa->array instanceof \Compile\Mir\ArrayAccess_) {
                    // a computed key is evaluated once, root level first, so the level guards may read the levels again
                    /** @var \Compile\Mir\ArrayAccess_[] $lvls */
                    $lvls = [];
                    for ($x = $aa; $x instanceof \Compile\Mir\ArrayAccess_; $x = $x->array) { $lvls[] = $x; }
                    foreach (\array_reverse($lvls) as $x) {
                        $xk = $x->index->kind;
                        if ($xk === Node::KIND_LOAD_LOCAL || $xk === Node::KIND_INT_CONST || $xk === Node::KIND_STRING_CONST) { continue; }
                        $litMark = \count($this->litElemDropRegs);
                        $out .= $this->emitNode($x->index);
                        $out .= $this->preEvalTempOwner($x->index, $litMark);
                        $peRel = $this->preEvalRelease . $peRel;
                        $this->preEvalNodes[] = $x->index;
                        $this->preEvalRegs[] = $this->lastValue;
                        $this->preEvalTypes[] = $this->lastValueType;
                    }
                    $nEndL = $this->ssa->allocLabel('nunset.end');
                    $g = $this->emitUnsetLevelGuards($aa, $nEndL);
                    if ($g === '') { $nEndL = ''; }
                    $out .= $g;
                }
                // An ERASED local base may hold an ArrayAccess object at run time:
                // test the tag, an object arm calls offsetUnset (the array arm
                // below took the object for a buffer header: SIGSEGV).
                $uEndL = '';
                if ($this->erasedBaseMayBeObject($aa->array)) {
                    $out .= $this->erasedBaseObjTest($aa->array);
                    $uIsObj = $this->objTestReg;
                    $uObjL = $this->ssa->allocLabel('eunset.obj');
                    $uArrL = $this->ssa->allocLabel('eunset.arr');
                    $uEndL = $this->ssa->allocLabel('eunset.end');
                    $out .= '  br i1 ' . $uIsObj . ', label %' . $uObjL . ', label %' . $uArrL . "\n";
                    $out .= $uObjL . ":\n";
                    $out .= $this->emitMethodCall(new \Compile\Mir\MethodCall_($aa->array, 'offsetUnset', [\Compile\Mir\IntConst::asWritten($aa->index)], Type::void()));
                    $out .= '  br label %' . $uEndL . "\n";
                    $out .= $uArrL . ":\n";
                }
                // `unset($obj[$k])` on an ArrayAccess object → `offsetUnset()`.
                if ($aa->array->type->kind === Type::KIND_OBJ
                    && $this->isArrayAccessClass($aa->array->type->class ?? '')) {
                    $mc = new \Compile\Mir\MethodCall_($aa->array, 'offsetUnset', [$this->keyAsWritten($aa->array, $aa->index)], Type::void());
                    $out .= $this->emitMethodCall($mc);
                } elseif ($aa->array->type->kind !== Type::KIND_STRING) {
                    $baseCell = $aa->array->type->kind === Type::KIND_CELL;
                    // Separate every SHARED level first, top-down, exactly as a
                    // write must: the unset below deletes in place, so
                    // `$copy = $this->map; unset($this->map[$k]);` took the entry
                    // out of `$copy` too, and `$m = $n; unset($n['x']['p']);` out
                    // of `$m['x']` (and, now that a closure slot gives its count
                    // back, dropped an env the copy still listed). The clones
                    // co-own what they share.
                    if ($this->unsetBaseIsWritable($aa->array)) {
                        $out .= $this->emitSeparatedArray($aa->array, $baseCell);
                    } else {
                        $out .= $this->emitNode($aa->array);
                        $out .= $this->arrayBaseToPtr($aa->array->type);
                    }
                    $arrPtr = $this->lastValue;
                    // An ABSENT nested parent stays absent: the write-back below
                    // would otherwise create the key php's unset never creates.
                    $nestedEndL = '';
                    if ($aa->array->kind === Node::KIND_ARRAY_ACCESS) {
                        $nIsNull = $this->ssa->allocReg();
                        $nestedDoL = $this->ssa->allocLabel('unset.do');
                        $nestedEndL = $this->ssa->allocLabel('unset.nend');
                        $out .= '  ' . $nIsNull . ' = icmp eq ptr ' . $arrPtr . ", null\n";
                        $out .= '  br i1 ' . $nIsNull . ', label %' . $nestedEndL . ', label %' . $nestedDoL . "\n" . $nestedDoL . ":\n";
                    }
                    $keyIsCell = $this->keyRidesCellChannel($aa->index);
                    $keyIsString = $aa->index->type->kind === Type::KIND_STRING
                        || $aa->index->kind === Node::KIND_STRING_CONST;
                    $out .= $this->emitNode($aa->index);
                    $out .= $keyIsString ? $this->coerceToPtr() : $this->coerceToI64();
                    $key = $this->lastValue;
                    // `unset($a[$k])` takes the slot's value away and, until
                    // now, released nothing — the array analogue of the
                    // overwrite leak ({@see \Compile\Debug::$rcElemSlotDrop}).
                    // Read the word BEFORE the helper removes the entry; drop it
                    // after, so the array never observes a freed element.
                    $dropFlavor = $this->elemSlotDropFlavor($aa->array->type);
                    $curE = '';
                    if ($dropFlavor !== '') {
                        $curE = $this->ssa->allocReg();
                        $getFn = $keyIsCell ? '@__mir_array_get_cell'
                            : ($keyIsString ? '@__mir_array_get_str' : '@__mir_array_get_int');
                        $out .= '  ' . $curE . ' = call i64 ' . $getFn . '(ptr ' . $arrPtr . ', '
                              . ($keyIsString ? 'ptr ' : 'i64 ') . $key
                              . ($keyIsString ? $this->litKeyHashArgs($aa->index) : '') . ")\n";
                    }
                    $dropArr = $arrPtr;
                    if ($keyIsCell && $this->unsetBaseIsWritable($aa->array)) {
                        $this->rt->needsCellKey = true;
                        $r = $this->ssa->allocReg();
                        $dropArr = $r;
                        $out .= '  ' . $r . ' = call ptr @__mir_array_unset_cell_at(ptr '
                              . $arrPtr . ', i64 ' . $key . ")\n";
                        $out .= $this->vecWriteBack($aa->array, $r, $baseCell);
                    } elseif ($keyIsCell) {
                        $this->rt->needsCellKey = true;
                        $out .= '  call void @__mir_array_unset_cell(ptr ' . $arrPtr . ', i64 ' . $key . ")\n";
                    } elseif ($keyIsString && $aa->array->kind !== Node::KIND_ARRAY_ACCESS
                        && $this->unsetBaseIsWritable($aa->array)) {
                        // A canonical int-string key unsets the INT key, which on a
                        // PACKED buffer promotes (relocates) like the int path. A nested
                        // base keeps the in-place call: its write-back would vivify an
                        // absent parent (`unset($a['zz']['y'])`).
                        $r = $this->ssa->allocReg();
                        $dropArr = $r;
                        $out .= '  ' . $r . ' = call ptr @__mir_array_unset_str_at(ptr '
                              . $arrPtr . ', ptr ' . $key . ")\n";
                        $out .= $this->vecWriteBack($aa->array, $r, $baseCell);
                    } elseif ($keyIsString) {
                        $out .= '  call void @__mir_array_unset_str(ptr ' . $arrPtr . ', ptr ' . $key . ")\n";
                    } elseif ($this->unsetBaseIsWritable($aa->array)) {
                        // An INT key on a PACKED buffer has to promote to the
                        // hashed layout first — that is the only one that can
                        // hold a hole, and PHP's unset never reindexes. The
                        // promote RELOCATES, so this needs the write-back path
                        // and therefore a base we can store through; a nested
                        // base (`$a[0][1]`) keeps the old in-place call, where a
                        // packed unset is still the historical no-op.
                        $r = $this->ssa->allocReg();
                        $dropArr = $r;
                        $out .= '  ' . $r . ' = call ptr @__mir_array_unset_at(ptr '
                              . $arrPtr . ', i64 ' . $key . ")\n";
                        $out .= $this->vecWriteBack($aa->array, $r, $baseCell);
                    } else {
                        $out .= '  call void @__mir_array_unset_int(ptr ' . $arrPtr . ', i64 ' . $key . ")\n";
                    }
                    // The unset helpers release the STORED key (their own +1);
                    // this drops the caller's lookup temp
                    // ({@see EmitLlvm::keyTempRelease}).
                    if ($keyIsCell || $keyIsString) {
                        $out .= $this->keyTempRelease($aa->index, $key, $keyIsCell);
                    }
                    if ($dropFlavor !== '') { $out .= $this->elemSlotReleaseIr($curE, $dropFlavor, $dropArr); }
                    if ($nestedEndL !== '') {
                        $out .= '  br label %' . $nestedEndL . "\n" . $nestedEndL . ":\n";
                    }
                }
                if ($uEndL !== '') {
                    $out .= '  br label %' . $uEndL . "\n" . $uEndL . ":\n";
                }
                if ($nEndL !== '') {
                    $out .= '  br label %' . $nEndL . "\n" . $nEndL . ":\n";
                }
                $out .= $peRel;
                $this->popPreEval($peMark);
            }
            // Property overloading: `unset($obj->undeclaredProp)` on a class
            // that defines __unset routes through `$obj->__unset('name')`.
            if ($t->kind === Node::KIND_PROPERTY_ACCESS) {
                $upa = $t;
                $ucls = $upa->object->type->class ?? '';
                // A readonly property cannot be unset from outside its declaring class.
                $uro = $ucls !== '' ? $this->readonlyDeclClass($ucls, $upa->property) : '';
                if ($uro !== '' && !\str_starts_with($this->frame->name, $uro . '__')) {
                    $out .= $this->emitThrowError('Cannot unset readonly property ' . $uro . '::$' . $upa->property);
                    continue;
                }
                if ($ucls !== '' && isset($this->classes[$ucls])
                    && $this->classes[$ucls]->propertyOffset($upa->property) === -1) {
                    $unCls = $this->resolveMethodClass($ucls, '__unset');
                    if ($unCls !== '') {
                        $out .= $this->emitNode($upa->object);
                        $out .= $this->coerceToPtr();
                        $out .= $this->emitMagicCall($unCls, '__unset', $this->lastValue, $upa->property, null);
                    } elseif ($this->classes[$ucls]->usesBag()) {
                        // A DYNAMIC property lives in the bag, so unset() has to
                        // remove the entry — leaving it there kept `isset()`
                        // answering true after an unset, which is the one thing
                        // php guarantees about that pair.
                        $bcd = $this->classes[$ucls];
                        $out .= $this->emitNode($upa->object);
                        $out .= $this->coerceToPtr();
                        $objP = $this->lastValue;
                        $bg = $this->ssa->allocReg();
                        $out .= '  ' . $bg . ' = getelementptr inbounds i8, ptr ' . $objP
                              . ', i64 ' . (string)$bcd->bagOffset() . "\n";
                        $bagI = $this->ssa->allocReg();
                        $out .= '  ' . $bagI . ' = load i64, ptr ' . $bg . "\n";
                        $bagP = $this->ssa->allocReg();
                        $out .= '  ' . $bagP . ' = inttoptr i64 ' . $bagI . " to ptr\n";
                        $kid = $this->pool->intern($upa->property);
                        $out .= '  call void @__mir_array_unset_str(ptr ' . $bagP
                              . ', ptr ' . $this->strLitId($kid) . ")\n";
                    }
                }
                // A DECLARED slot: release what it holds and clear it. This used
                // to be a deliberate no-op, which made `unset($o->prop)` both a
                // leak (the value was never given back) and a php-parity bug
                // (`isset()` kept answering true). The release takes the SAME
                // flavor the overwrite path does ({@see propSlotDropsOldValue}),
                // after the slot is cleared.
                if ($ucls !== '' && isset($this->classes[$ucls])
                    && $this->classes[$ucls]->propertyOffset($upa->property) >= 0) {
                    $out .= $this->emitNode($upa->object);
                    $out .= $this->coerceToPtr();
                    $uObjP = $this->lastValue;
                    $uType = $this->classes[$ucls]->propertyTypes[$upa->property] ?? null;
                    $uStore = new \Compile\Mir\StoreProperty(
                        $upa->object, $upa->property,
                        new \Compile\Mir\NullConst(Type::null_()), Type::null_());
                    $uDrop = $this->propSlotDropsOldValue($uStore, $uType);
                    $uGep = $this->ssa->allocReg();
                    $out .= '  ' . $uGep . ' = getelementptr inbounds i8, ptr ' . $uObjP
                          . ', i64 ' . (string)$this->propertyOffset($upa->object, $upa->property) . "\n";
                    $uOld = '';
                    if ($uDrop !== '') {
                        $uOld = $this->ssa->allocReg();
                        $out .= '  ' . $uOld . ' = load i64, ptr ' . $uGep . "\n";
                    }
                    $out .= $this->emitSlotStore($uGep,
                        $this->slotHolder($upa->object, $upa->property), $upa->property, '0');
                    // php: an unset typed property is uninitialized again.
                    $out .= $this->emitInitClear($uObjP, $this->initMapHolder($upa->object, $upa->property),
                        $upa->property, $this->propertyOffset($upa->object, $upa->property));
                    if ($uOld !== '') { $out .= $this->rcReleaseReg($uOld, $uDrop); }
                }
                // Same thing with the receiver's class ERASED — dispatch at
                // runtime. Gate on "not a KNOWN class", never on `=== ''` — see
                // the isset note.
                if (!isset($this->classes[$ucls])) {
                    $um = $this->magicPropHolders($upa->property, '__unset');
                    if ($um !== []) {
                        $out .= $this->emitObjPtrOf($upa->object);
                        $objPtr = $this->lastValue;
                        $endU = $this->ssa->allocLabel('unm.end');
                        $isnullU = $this->ssa->allocReg();
                        $out .= '  ' . $isnullU . ' = icmp eq ptr ' . $objPtr . ", null\n";
                        $liveU = $this->ssa->allocLabel('unm.live');
                        $out .= '  br i1 ' . $isnullU . ', label %' . $endU . ', label %' . $liveU . "\n";
                        $out .= $liveU . ":\n";
                        $out .= $this->emitLoadClassId($objPtr);
                        $defU = $this->ssa->allocLabel('unm.default');
                        $sw = '  switch i64 ' . $this->classIdReg . ', label %' . $defU . " [\n";
                        $bd = '';
                        foreach ($um as $cnameU => $declU) {
                            $lblU = $this->ssa->allocLabel('unm.case');
                            $sw .= '    i64 ' . (string)$this->classes[$cnameU]->classId . ', label %' . $lblU . "\n";
                            $bd .= $lblU . ":\n";
                            $bd .= $this->emitMagicCall($declU, '__unset', $objPtr, $upa->property, null);
                            $bd .= '  br label %' . $endU . "\n";
                        }
                        $sw .= "  ]\n";
                        $out .= $sw . $bd . $defU . ":\n";
                        $out .= '  br label %' . $endU . "\n";
                        $out .= $endU . ":\n";
                    }
                }
            }
            // `unset($o->{$name})`: a dynamic property lives in the bag; drop the entry.
            if ($t->kind === Node::KIND_DYN_PROP) {
                $dcls = $t->object->type->class ?? '';
                if ($dcls !== '' && isset($this->classes[$dcls]) && $this->classes[$dcls]->usesBag()) {
                    $out .= $this->emitDynMemberKey($t->name);
                    $dKey = $this->lastValue;
                    $out .= $this->emitNode($t->object);
                    $out .= $this->coerceToPtr();
                    $dObj = $this->lastValue;
                    $dg = $this->ssa->allocReg();
                    $out .= '  ' . $dg . ' = getelementptr inbounds i8, ptr ' . $dObj
                          . ', i64 ' . (string)$this->classes[$dcls]->bagOffset() . "\n";
                    $dBagI = $this->ssa->allocReg();
                    $out .= '  ' . $dBagI . ' = load i64, ptr ' . $dg . "\n";
                    $dBagP = $this->ssa->allocReg();
                    $out .= '  ' . $dBagP . ' = inttoptr i64 ' . $dBagI . " to ptr\n";
                    $out .= '  call void @__mir_array_unset_str(ptr ' . $dBagP . ', ptr ' . $dKey . ")\n";
                }
            }
            // vec element unset still deferred (needs hole / shift semantics).
        }
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /** A base {@see vecWriteBack} can store a relocated buffer through: a plain
     *  local (including a by-ref param or a `global`) or an object property. */
    private function unsetBaseIsWritable(Node $base): bool
    {
        // A NESTED base is written back level by level ({@see
        // emitSeparatedArray}) when its root can be.
        if ($base->kind === Node::KIND_ARRAY_ACCESS) {
            $pk = $base->array->type->kind;
            if (!$base->array->type->isArray() && $pk !== Type::KIND_CELL && $pk !== Type::KIND_UNKNOWN) { return false; }
            return $this->unsetBaseIsWritable($base->array);
        }
        if ($base->kind === Node::KIND_LOAD_LOCAL) {
            return isset($this->locals->slots[$base->name])
                || isset($this->locals->globalBacked[$base->name]);
        }
        return $base->kind === Node::KIND_PROPERTY_ACCESS;
    }

    private function emitStaticProp(\Compile\Mir\StaticProp_ $n): string
    {
        $reg = $this->ssa->allocReg();
        $out = '  ' . $reg . ' = load i64, ptr ' . $n->global . ($this->nbufSlotTag ? $this->nbufTbaa(false) : '') . "\n";
        if ($n->type->kind === Type::KIND_FLOAT) {
            $regF = $this->ssa->allocReg();
            $out .= '  ' . $regF . ' = bitcast i64 ' . $reg . " to double\n";
            $this->lastValue = $regF;
            $this->lastValueType = 'double';
        } else {
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
        }
        if ($n->type->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
            if ($this->cellAssert) {
                $out .= $this->emitCellAssert($this->lastValue, $n->type->kind, $n->global, $n->type->toString());
            }
        }
        return $out;
    }

    private function emitStoreStaticProp(\Compile\Mir\StoreStaticProp_ $n): string
    {
        if ($n->declared !== null && $n->declared->kind === Type::KIND_FLOAT && $n->value->type->kind === Type::KIND_INT) {
            $n->value = new \Compile\Mir\Cast('float', $n->value, Type::float_());
        }
        $out = $this->emitNode($n->value);
        // A CELL-declared slot (`public static mixed $x`) is self-describing: the
        // READ side decodes it by tag, so the store must NaN-box. Storing raw made
        // every scalar come back as a denormal float — `C::$s = 42; C::$s === 42`
        // was false, and `AsyncHook::clear()`'s `= null` left every hook reading as
        // NON-null, so fclose() after async() called through a null closure.
        // An ARRAY or an OBJECT is boxed too (docs/design/value-channels.md,
        // P2/P3): the slot's readers are all cell-typed, so a raw pointer under
        // a cell claim read back as a denormal float. An array is boxed FLAT —
        // the same buffer under a tag, its own element hint intact — never the
        // cell rebuild: the rebuild consumes a fresh source, and the assignment
        // EXPRESSION still yields that source (`self::$d ?? self::$d = [...]`
        // read a freed buffer). The slot retains or takes the buffer exactly
        // as the raw store did; cell readers decode its elements by the hint.
        // Closures, enums and structs carry no tag a consumer could trust and
        // stay raw ({@see EmitLlvmLocals::viewSlotBoxes}).
        $dk = $n->declared === null ? null : $n->declared->kind;
        $vt = $n->value->type;
        $box = ($dk === Type::KIND_CELL || $dk === Type::KIND_UNKNOWN)
            && $this->viewSlotBoxes($vt);
        // Enum ordinals are the one array a FLAT box cannot describe (no element
        // hint, #513): the slot takes a fresh rebuild with each ordinal resolved
        // to its singleton, and the expression yields that rebuild, raw — an
        // owned-temp source is consumed by it.
        if ($box && $this->holdsEnumOrdinals($vt)) {
            $out .= $this->boxToCell($vt, $n->value);
            $cell = $this->lastValue;
            $out .= $this->storeStaticPropSlot($n->global, $cell, 'cell');
            $raw = $this->ssa->allocReg();
            $out .= '  ' . $raw . ' = and i64 ' . $cell . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
            $this->lastValue = $raw;
            $this->lastValueType = 'i64';
            return $out;
        }
        // The same into a raw bare-`array` slot (`public static array $x`): the
        // slot takes the fresh rebuild raw, no retain owed.
        if (!$box && $n->declared !== null && $dk === Type::KIND_ARRAY
            && $this->enumOrdinalsIntoErased($vt, $n->declared)) {
            $out .= $this->rebuildEnumOrdinals($n->value);
            $val = $this->lastValue;
            $out .= $this->storeStaticPropSlot($n->global, $val, $this->discardReleaseFlavor($n->declared));
            $this->lastValue = $val;
            $this->lastValueType = 'i64';
            return $out;
        }
        // A float is boxed from the DOUBLE register: coercing to i64 first would
        // hand box_float the bit pattern as an integer (1.5 stored as 4.6e18).
        // Floats are not rc-managed, so nothing is owed to the retain below.
        //
        // An assignment is an EXPRESSION, and its value is the value ASSIGNED,
        // not the slot's storage encoding — so what escapes in `lastValue` must
        // match `$n->type` (the RHS type), which is what every consumer trusts.
        // Returning the BOXED word made `$v = (M::$d = 'x')` hand a NaN-tagged
        // pointer to a consumer typed `string`: it inttoptr'd and dereferenced
        // it (SIGSEGV), and `$v = (M::$i = 42)` silently read -4222124650659798.
        // emitStoreLocal keeps this invariant; this is the same rule.
        if ($box && $n->value->type->kind === Type::KIND_FLOAT) {
            $res = $this->lastValue;
            $resTy = $this->lastValueType;
            $out .= $this->boxToCell($n->value->type, $n->value);
            $out .= $this->storeStaticPropSlot($n->global, $this->lastValue, 'cell');
            $this->lastValue = $res;
            $this->lastValueType = $resTy;
            return $out;
        }
        // The mirror image of the box above, and it was missing: a CELL value
        // stored into a CONCRETELY-typed slot must be UNBOXED, or the tagged bits
        // land in a slot every reader treats as that raw type. `public static int
        // $m` written through an erased closure parameter read back as
        // -4222124650655744, and `public static string $s` SIGSEGV'd — the reader
        // inttoptr'd the tag. The INSTANCE property store has done this for a
        // while ({@see emitStoreProperty}); only the static path never learned it,
        // which is why a typed instance slot was right and a typed static slot was
        // not through the very same channel.
        //
        // Concrete only. A CELL or UNKNOWN declaration is the box arm's business
        // above, and UNKNOWN is also the unhinted-static slot whose encoding
        // depends on the kind STORED — that one is the element-repr epic, not a
        // store this predicate can settle.
        $dcT = null;
        if ($n->value->type->kind === Type::KIND_CELL && $n->declared !== null
            && $dk !== Type::KIND_CELL && $dk !== Type::KIND_UNKNOWN) {
            $dcT = $n->declared;
            $out .= $this->unboxCellToType($dcT);
        }
        $out .= $this->coerceToI64();
        $val = $this->lastValue;
        $res = $val;
        // A static prop is a program-lifetime owner of an obj value. The retain
        // happens on the RAW pointer, BEFORE any boxing — a tagged cell would
        // mis-locate the rc header (same rule as the instance-property store).
        // Once unboxed the payload IS raw, so the retain is chosen from the
        // declared type instead of the cell's null (which retains nothing).
        $out .= $this->rcRetainByType($n->value, $val, $dcT, 5);
        // An already-boxed value into a CELL slot: the slot drops the old word by
        // tag below, so a borrowed one (a `mixed` param) takes its count by tag
        // too — rcRetainByType bails on a cell. `Hook::install(fn …)` stored a
        // closure its caller then released.
        $vk = $n->value->type->kind;
        if (($dk === Type::KIND_CELL || $dk === Type::KIND_UNKNOWN) && $box && ($vk === Type::KIND_CELL || $vk === Type::KIND_UNKNOWN)) {
            $this->lastValue = $val;
            $this->lastValueType = 'i64';
            $out .= $this->retainCellPayload($n->value);
            $this->lastValue = $val;
            $this->lastValueType = 'i64';
        }
        if ($box) {
            $out .= $this->boxForViewSlot($vt, $n->value);
            $val = $this->lastValue;
        }
        $drop = $box ? 'cell' : ($n->declared !== null && $dk !== Type::KIND_UNKNOWN
            ? $this->own->staticSlotFlavor($n->declared) : '');
        $out .= $this->storeStaticPropSlot($n->global, $val, $drop);
        $this->lastValue = $res;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * The static slot owns what it holds: the new word (already retained)
     * goes in, then the old one is released by the SLOT's flavor — the same
     * order as an instance property store, so a destructor the release runs
     * sees the new value, and a self-assignment goes 1 → 2 → 1. Without it
     * php-cs-fixer's `Tokens::clearCache()` (`self::$cache = []`) kept every
     * file's token collection alive, ~1 MB a file.
     */
    private function storeStaticPropSlot(string $global, string $val, string $drop): string
    {
        $out = '';
        $old = '';
        if ($drop !== '') {
            $old = $this->ssa->allocReg();
            $out .= '  ' . $old . ' = load i64, ptr ' . $global . "\n";
        }
        $out .= '  store i64 ' . $val . ', ptr ' . $global . "\n";
        $this->noteCellSinkStored($val);
        if ($old !== '') { $out .= $this->rcReleaseReg($old, $drop); }
        return $out;
    }

    /**
     * Resolve the emitted function name for a method call honouring late
     * static binding. `$owner` declares the body; `$scope` is the called
     * class (`static::`). When `$owner` has a per-descendant specialisation
     * for `$scope` (`<owner>__<method>__lsb<scope>`), return it; otherwise the
     * plain `<owner>__<method>` (which already binds `static == owner`).
     */
    private function lsbTarget(string $owner, string $method, string $scope): string
    {
        $base = $owner . '__' . $method;
        if ($scope !== '' && $scope !== $owner) {
            $spec = $base . '__lsb' . $scope;
            if (isset($this->sigs->paramTypes[$spec])) { return $spec; }
        }
        return $base;
    }

    /**
     * `Enum::cases()` → a fresh vec of every case's ordinal (0..N-1) in
     * declaration order, element type obj<Enum>. N is a compile-time constant,
     * so the appends are unrolled (matches the __mir_array_alloc + append idiom
     * used by array_keys). lastValue ← the vec ptr.
     */
    private function emitEnumCases(string $enum): string
    {
        $ed = $this->enums[$enum];
        $n = \count($ed->caseNames);
        $cur = $this->ssa->allocReg();
        $out = '  ' . $cur . ' = call ptr @__mir_array_alloc(i64 ' . (string)$n . ")\n";
        $i = 0;
        while ($i < $n) {
            $nx = $this->ssa->allocReg();
            $out .= '  ' . $nx . ' = call ptr @__mir_array_append(ptr ' . $cur
                  . ', i64 ' . (string)$i . ")\n";
            $cur = $nx;
            $i = $i + 1;
        }
        $this->lastValue = $cur;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * Backed-enum `from($v)` / `tryFrom($v)`. Unrolled scan of the constant
     * `@<Enum>__values` table: a hit yields the case (from → raw ordinal;
     * tryFrom → box_object(singleton), a nullable-enum cell); a miss throws a
     * catchable `ValueError` (from) or yields box_null (tryFrom).
     */
    private function emitEnumFrom(string $enum, Node $arg, bool $try): string
    {
        $ed = $this->enums[$enum];
        $n = \count($ed->caseNames);
        $isStr = $this->edBacking($ed) === 'string';
        // The scan compares raw words: an erased argument (`$d['type'] ?? 'js'`) is converted
        // first, as php coerces it, or the compare reads the tag bits as a pointer.
        $backing = $isStr ? Type::string_() : Type::int_();
        if ($arg->type->kind !== $backing->kind) {
            $arg = new \Compile\Mir\Cast($isStr ? 'string' : 'int', $arg, $backing);
        }
        $out = $this->emitNode($arg);
        $out .= $isStr ? $this->coerceToPtr() : $this->coerceToI64();
        $needle = $this->lastValue;
        // Evaluated once: the miss path's message reads it back.
        $sn = '__efrom' . \substr($this->ssa->allocReg(), 2);
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        if ($isStr) {
            $wi = $this->ssa->allocReg();
            $out .= '  ' . $wi . ' = ptrtoint ptr ' . $needle . " to i64\n" . '  store i64 ' . $wi . ', ptr ' . $slot . "\n";
        } else {
            $out .= '  store i64 ' . $needle . ', ptr ' . $slot . "\n";
        }
        $this->locals->slots[$sn] = $slot;
        $arg = new \Compile\Mir\LoadLocal($sn, $backing);
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $done = $this->ssa->allocLabel('efrom.done');
        $vt = $isStr ? 'ptr' : 'i64';
        for ($i = 0; $i < $n; $i = $i + 1) {
            $hit = $this->ssa->allocLabel('efrom.hit');
            $nextL = $this->ssa->allocLabel('efrom.next');
            $g = $this->ssa->allocReg();
            $out .= '  ' . $g . ' = getelementptr [' . (string)$n . ' x ' . $vt . '], ptr @'
                  . $this->mangle($enum) . '__values, i64 0, i64 ' . (string)$i . "\n";
            $v = $this->ssa->allocReg();
            $out .= '  ' . $v . ' = load ' . $vt . ', ptr ' . $g . "\n";
            $eq = $this->ssa->allocReg();
            if ($isStr) {
                $out .= '  ' . $eq . ' = call i1 @__mir_str_eq(ptr ' . $needle . ', ptr ' . $v . ")\n";
            } else {
                $out .= '  ' . $eq . ' = icmp eq i64 ' . $needle . ', ' . $v . "\n";
            }
            $out .= '  br i1 ' . $eq . ', label %' . $hit . ', label %' . $nextL . "\n";
            $out .= $hit . ":\n";
            if ($try) {
                $cg = $this->ssa->allocReg();
                $out .= '  ' . $cg . ' = getelementptr [' . (string)$n . ' x i64], ptr @'
                      . $this->mangle($enum) . '__cases, i64 0, i64 ' . (string)$i . "\n";
                $dp = $this->ssa->allocReg();
                $out .= '  ' . $dp . ' = load i64, ptr ' . $cg . "\n";
                $pp = $this->ssa->allocReg();
                $out .= '  ' . $pp . ' = inttoptr i64 ' . $dp . " to ptr\n";
                $bx = $this->ssa->allocReg();
                $out .= '  ' . $bx . ' = call i64 @__manticore_box_object(ptr ' . $pp . ")\n";
                $out .= '  store i64 ' . $bx . ', ptr ' . $res . "\n";
            } else {
                $out .= '  store i64 ' . (string)$i . ', ptr ' . $res . "\n";
            }
            $out .= '  br label %' . $done . "\n";
            $out .= $nextL . ":\n";
        }
        // Fell through every case → miss.
        if ($try) {
            $out .= '  store i64 -3659174697238528, ptr ' . $res . "\n"; // box_null
            $out .= '  br label %' . $done . "\n";
        } else {
            // PHP's exact message: `"<v>" is not a valid backing value for enum
            // <Name>` (string values quoted; int values bare) — built at runtime
            // so getMessage() matches.
            $tail = new \Compile\Mir\StringConst(
                ' is not a valid backing value for enum ' . $enum, Type::string_());
            if ($isStr) {
                $msgNode = new \Compile\Mir\Concat(
                    new \Compile\Mir\Concat(
                        new \Compile\Mir\StringConst('"', Type::string_()), $arg),
                    new \Compile\Mir\Concat(
                        new \Compile\Mir\StringConst('"', Type::string_()), $tail));
            } else {
                $msgNode = new \Compile\Mir\Concat($arg, $tail);
            }
            $throw = new \Compile\Mir\Throw_(
                new \Compile\Mir\NewObj('ValueError', [
                    $msgNode,
                    new \Compile\Mir\IntConst(0, Type::int_()),
                    new \Compile\Mir\NullConst(Type::obj('Throwable')),
                ], Type::obj('ValueError')),
                Type::void(),
            );
            // emitNode(Throw_) raises + `unreachable`, then leaves a trailing
            // empty `dead.N:` block — terminate it into `done` so the label that
            // follows is well-formed (the branch is itself dead: the throw never
            // returns). `res` is unset on this path but never loaded live.
            $out .= $this->emitNode($throw);
            $out .= '  br label %' . $done . "\n";
        }
        $out .= $done . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** The `$newThis` of a rebind as a raw object word: an erased (cell/unknown) object is NaN-boxed, and the `$this` slot holds the bare pointer. */
    private function emitNewThis(Node $objNode): string
    {
        $out = $this->emitNode($objNode);
        $out .= $this->coerceToI64();
        if ($objNode->type->kind === Type::KIND_CELL || $objNode->type->kind === Type::KIND_UNKNOWN) {
            $um = $this->ssa->allocReg();
            $out .= '  ' . $um . ' = and i64 ' . $this->lastValue . ", 281474976710655\n";
            $this->lastValue = $um;
            $this->lastValueType = 'i64';
        }
        return $out;
    }

    /** Copy a closure's env struct, rebinding the `$this` slot (struct slot 1)
     *  to `$objNode`. Shared by Closure::bind / ->bindTo / ->call. The bound
     *  value carries the same fn ptr (slot 0), so an invoke dispatches through
     *  it; class_id dispatch resolves `$this->prop` against the new object. */
    private function emitClosureRebind(Node $fnNode, Node $objNode): string
    {
        $out = $this->emitNode($fnNode);
        if ($fnNode->type->kind === Type::KIND_CELL || $fnNode->type->kind === Type::KIND_UNKNOWN) {
            $out .= $this->coerceToI64();
            $um = $this->ssa->allocReg();
            $out .= '  ' . $um . ' = and i64 ' . $this->lastValue . ", 281474976710655\n";
            $this->lastValue = $um;
            $this->lastValueType = 'i64';
        }
        $out .= $this->coerceToPtr();
        $src = $this->lastValue;
        // Env size from the static closure type. A receiver with no literal
        // behind its type reads its layout at run time instead: assuming the
        // `[fn, $this]` shape overwrote a `static fn () use ($x)` capture with
        // the new `$this` (php-cs-fixer unbinding a capturing validator).
        $fnName = $fnNode->type->class ?? '';
        if (!isset($this->closureCaptures[$fnName])) {
            return $out . $this->emitClosureRebindErased($src, $objNode);
        }
        $cnt = $this->closureCaptures[$fnName];
        $slots = 1 + $cnt;
        // The copy gets its own lifetime header, taken FROM THE SOURCE AT
        // RUNTIME: the source's magic says whether it owns anything, and its
        // retain/drop pair describes exactly what. Reading them off the header
        // instead of naming `__closure_N__mc_retain` here keeps this correct for
        // a dynamic rebind — and independent of which function the compiler
        // happens to emit first. A source with no header copies a zero magic,
        // and every helper then leaves the copy alone: the old
        // never-freed behaviour, which leaks but cannot dangle.
        $this->rt->needsClosureRc = true;
        $hdr = \Compile\MemoryAbi::STRING_HEADER_SIZE;
        $base = $this->ssa->allocReg();
        $out .= '  ' . $base . ' = call ptr @__mir_alloc(i64 '
              . (string)($hdr + 8 * ($slots + 2)) . ")\n";
        $buf = $this->ssa->allocReg();
        $out .= '  ' . $buf . ' = getelementptr inbounds i8, ptr ' . $base
              . ', i64 ' . (string)$hdr . "\n";
        $srcMagic = $this->closureHdrLoad($src, \Compile\MemoryAbi::STRING_HASH_OFFSET);
        $out .= $this->closureHdrLoadOut;
        $srcRet = $this->closureHdrLoad($src, \Compile\MemoryAbi::CLOSURE_RETAIN_OFFSET);
        $out .= $this->closureHdrLoadOut;
        $srcDrop = $this->closureHdrLoad($src, \Compile\MemoryAbi::CLOSURE_DROP_OFFSET);
        $out .= $this->closureHdrLoadOut;
        $out .= $this->closureMagicTestIr($srcMagic);
        $isOurs = $this->closureIsOursReg;
        $magicV = $this->ssa->allocReg();
        // The copy is not in the closure root buffer yet: its slot bits go, and
        // `__mir_closure_birth` below buffers it when it captures a box.
        $srcOwn = $this->ssa->allocReg();
        $out .= '  ' . $srcOwn . ' = and i64 ' . $srcMagic . ', ' . (string)~\Compile\MemoryAbi::CLOSURE_SLOT_MASK . "\n";
        $out .= '  ' . $magicV . ' = select i1 ' . $isOurs . ', i64 ' . $srcOwn . ", i64 0\n";
        $out .= $this->closureHdrStore($buf, \Compile\MemoryAbi::STRING_HASH_OFFSET, $magicV);
        $out .= $this->closureHdrStore($buf, \Compile\MemoryAbi::CLOSURE_RETAIN_OFFSET, $srcRet);
        $out .= $this->closureHdrStore($buf, \Compile\MemoryAbi::CLOSURE_DROP_OFFSET, $srcDrop);
        $out .= $this->closureHdrStore($buf, \Compile\MemoryAbi::STRING_RC_OFFSET, '1');
        for ($i = 0; $i < $slots; $i = $i + 1) {
            $sg = $this->ssa->allocReg();
            $out .= '  ' . $sg . ' = getelementptr inbounds i64, ptr ' . $src . ', i64 ' . (string)$i . "\n";
            $sv = $this->ssa->allocReg();
            $out .= '  ' . $sv . ' = load i64, ptr ' . $sg . "\n";
            $dg = $this->ssa->allocReg();
            $out .= '  ' . $dg . ' = getelementptr inbounds i64, ptr ' . $buf . ', i64 ' . (string)$i . "\n";
            $out .= '  store i64 ' . $sv . ', ptr ' . $dg . "\n";
        }
        $out .= $this->closureTailCopyIr($src, $buf, (string)$slots, $isOurs);
        $hasThis = $this->closureHasThis[$fnName] ?? true;
        if ($hasThis && $cnt >= 1) {
            $out .= $this->emitNewThis($objNode);
            $objV = $this->lastValue;
            $tg = $this->ssa->allocReg();
            $out .= '  ' . $tg . ' = getelementptr inbounds i64, ptr ' . $buf . ", i64 1\n";
            $out .= '  store i64 ' . $objV . ', ptr ' . $tg . "\n";
        }
        // AFTER the `$this` slot is settled, so the retain co-owns the object
        // this copy actually holds and not the one it replaced — one +1 per
        // slot the copy's own drop will later release. Indirect through the
        // header, and skipped entirely when the source had none.
        $retL = $this->ssa->allocLabel('cbind.ret');
        $endL = $this->ssa->allocLabel('cbind.end');
        $hasRet = $this->ssa->allocReg();
        $out .= '  ' . $hasRet . ' = icmp ne i64 ' . $srcRet . ", 0\n";
        $out .= '  br i1 ' . $hasRet . ', label %' . $retL . ', label %' . $endL . "\n";
        $out .= $retL . ":\n";
        $rf = $this->ssa->allocReg();
        $out .= '  ' . $rf . ' = inttoptr i64 ' . $srcRet . " to ptr\n";
        $out .= '  call void ' . $rf . '(ptr ' . $buf . ")\n";
        $out .= '  call void @__mir_closure_birth(ptr ' . $buf . ")\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $this->lastValue = $buf;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** A rebound env's tail: its own handle, the source's view (a source without our header has none). */
    private function closureTailCopyIr(string $src, string $buf, string $slots, string $isOurs): string
    {
        $out = '';
        $sel = $this->ssa->allocReg();
        $from = $this->ssa->allocReg();
        $out .= '  ' . $from . ' = add i64 ' . $slots . ", 1\n";
        $gp = $this->ssa->allocReg();
        $out .= '  ' . $gp . ' = getelementptr i64, ptr ' . $src . ', i64 ' . $from . "\n";
        $safe = $this->ssa->allocReg();
        $out .= '  ' . $safe . ' = select i1 ' . $isOurs . ', ptr ' . $gp . ', ptr ' . $src . "\n";
        $w = $this->ssa->allocReg();
        $out .= '  ' . $w . ' = load i64, ptr ' . $safe . "\n";
        $out .= '  ' . $sel . ' = select i1 ' . $isOurs . ', i64 ' . $w . ", i64 0\n";
        return $out . $this->closureTailIr($buf, $slots, $sel);
    }

    /**
     * {@see emitClosureRebind} for a receiver whose literal is not known here:
     * the env's slot count and whether slot 1 is `$this` come from the shape
     * bits of its magic word ({@see \Compile\MemoryAbi::CLOSURE_SHAPE_SHIFT}).
     * An env without our header keeps the old `[fn, $this]` assumption.
     */
    private function emitClosureRebindErased(string $src, Node $objNode): string
    {
        $this->rt->needsClosureRc = true;
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        $hdr = \Compile\MemoryAbi::STRING_HEADER_SIZE;
        $out = $this->emitNewThis($objNode);
        $objV = $this->lastValue;
        $srcMagic = $this->closureHdrLoad($src, \Compile\MemoryAbi::STRING_HASH_OFFSET);
        $out .= $this->closureHdrLoadOut;
        $out .= $this->closureMagicTestIr($srcMagic);
        $isOurs = $this->closureIsOursReg;
        $sh = $this->ssa->allocReg();
        $out .= '  ' . $sh . ' = lshr i64 ' . $srcMagic . ', ' . (string)\Compile\MemoryAbi::CLOSURE_SHAPE_SHIFT . "\n";
        $shm = $this->ssa->allocReg();
        $out .= '  ' . $shm . ' = and i64 ' . $sh . ", 65535\n";
        $shape = $this->ssa->allocReg();
        $out .= '  ' . $shape . ' = select i1 ' . $isOurs . ', i64 ' . $shm . ", i64 5\n";
        $slots = $this->ssa->allocReg();
        $out .= '  ' . $slots . ' = lshr i64 ' . $shape . ", 1\n";
        $bytes = $this->ssa->allocReg();
        $out .= '  ' . $bytes . ' = shl i64 ' . $slots . ", 3\n";
        $tot = $this->ssa->allocReg();
        $out .= '  ' . $tot . ' = add i64 ' . $bytes . ', ' . (string)($hdr + 16) . "\n";
        $base = $this->ssa->allocReg();
        $out .= '  ' . $base . ' = call ptr @__mir_alloc(i64 ' . $tot . ")\n";
        $buf = $this->ssa->allocReg();
        $out .= '  ' . $buf . ' = getelementptr inbounds i8, ptr ' . $base . ', i64 ' . (string)$hdr . "\n";
        $srcRet = $this->closureHdrLoad($src, \Compile\MemoryAbi::CLOSURE_RETAIN_OFFSET);
        $out .= $this->closureHdrLoadOut;
        $srcDrop = $this->closureHdrLoad($src, \Compile\MemoryAbi::CLOSURE_DROP_OFFSET);
        $out .= $this->closureHdrLoadOut;
        $magicV = $this->ssa->allocReg();
        // The copy is not in the closure root buffer yet: its slot bits go, and
        // `__mir_closure_birth` below buffers it when it captures a box.
        $srcOwn = $this->ssa->allocReg();
        $out .= '  ' . $srcOwn . ' = and i64 ' . $srcMagic . ', ' . (string)~\Compile\MemoryAbi::CLOSURE_SLOT_MASK . "\n";
        $out .= '  ' . $magicV . ' = select i1 ' . $isOurs . ', i64 ' . $srcOwn . ", i64 0\n";
        $out .= $this->closureHdrStore($buf, \Compile\MemoryAbi::STRING_HASH_OFFSET, $magicV);
        $out .= $this->closureHdrStore($buf, \Compile\MemoryAbi::CLOSURE_RETAIN_OFFSET, $srcRet);
        $out .= $this->closureHdrStore($buf, \Compile\MemoryAbi::CLOSURE_DROP_OFFSET, $srcDrop);
        $out .= $this->closureHdrStore($buf, \Compile\MemoryAbi::STRING_RC_OFFSET, '1');
        $out .= '  call ptr @memcpy(ptr ' . $buf . ', ptr ' . $src . ', i64 ' . $bytes . ")\n";
        $out .= $this->closureTailCopyIr($src, $buf, $slots, $isOurs);
        $ht = $this->ssa->allocReg();
        $out .= '  ' . $ht . ' = and i64 ' . $shape . ", 1\n";
        $htB = $this->ssa->allocReg();
        $out .= '  ' . $htB . ' = icmp ne i64 ' . $ht . ", 0\n";
        $thisL = $this->ssa->allocLabel('cbind.this');
        $retL = $this->ssa->allocLabel('cbind.ret');
        $endL = $this->ssa->allocLabel('cbind.end');
        $chkL = $this->ssa->allocLabel('cbind.chk');
        $out .= '  br i1 ' . $htB . ', label %' . $thisL . ', label %' . $chkL . "\n";
        $out .= $thisL . ":\n";
        $tg = $this->ssa->allocReg();
        $out .= '  ' . $tg . ' = getelementptr inbounds i64, ptr ' . $buf . ", i64 1\n";
        $out .= '  store i64 ' . $objV . ', ptr ' . $tg . "\n";
        $out .= '  br label %' . $chkL . "\n";
        $out .= $chkL . ":\n";
        $hasRet = $this->ssa->allocReg();
        $out .= '  ' . $hasRet . ' = icmp ne i64 ' . $srcRet . ", 0\n";
        $out .= '  br i1 ' . $hasRet . ', label %' . $retL . ', label %' . $endL . "\n";
        $out .= $retL . ":\n";
        $rf = $this->ssa->allocReg();
        $out .= '  ' . $rf . ' = inttoptr i64 ' . $srcRet . " to ptr\n";
        $out .= '  call void ' . $rf . '(ptr ' . $buf . ")\n";
        $out .= '  call void @__mir_closure_birth(ptr ' . $buf . ")\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $this->lastValue = $buf;
        $this->lastValueType = 'ptr';
        return $out;
    }

    private string $closureIsOursReg = '';

    /** `($magic & CLOSURE_MAGIC_MASK) == CLOSURE_TAG_MAGIC` → {@see $closureIsOursReg}. */
    private function closureMagicTestIr(string $magic): string
    {
        $mm = $this->ssa->allocReg();
        $out = '  ' . $mm . ' = and i64 ' . $magic . ', ' . (string)\Compile\MemoryAbi::CLOSURE_MAGIC_MASK . "\n";
        $is = $this->ssa->allocReg();
        $out .= '  ' . $is . ' = icmp eq i64 ' . $mm . ', ' . (string)\Compile\MemoryAbi::CLOSURE_TAG_MAGIC . "\n";
        $this->closureIsOursReg = $is;
        return $out;
    }

    /** A receiver's static class name, or '' when it has none. `Type::$class` is
     *  meaningful only on an OBJ type — reading it off a cell through `?? ''`
     *  hands back a raw 0 that does not compare equal to null natively. */
    private function staticClassOf(\Compile\Mir\Node $recv): string
    {
        $t = $recv->type;
        if ($t->kind !== Type::KIND_OBJ) { return ''; }
        return \ltrim($t->class ?? '', '\\');
    }

    /**
     * The `#[\Deprecated]` line for a method / static-method call, or ''.
     * Keyed by the DECLARING class, so an inherited call resolves to the
     * declaration that actually runs — exactly what php reports.
     */
    private function deprecatedMethodDiag(string $class, string $method, int $line): string
    {
        if ($class === '') { return ''; }
        $decl = $this->resolveMethodClass($class, $method);
        if ($decl === '') { $decl = $class; }
        $msg = $this->deprecatedMethods[$decl . '::' . $method] ?? '';
        if ($msg === '') { return ''; }
        return $this->emitDiagnosticLine('Deprecated', $msg, $line);
    }

    private function emitStaticCall(\Compile\Mir\StaticCall_ $n): string
    {
        $depDiag = $this->deprecatedMethodDiag(\ltrim($n->class, '\\'), $n->method, $n->line);
        if ($depDiag !== '') { return $depDiag . $this->emitStaticCallInner($n); }
        return $this->emitStaticCallInner($n);
    }

    private function emitStaticCallInner(\Compile\Mir\StaticCall_ $n): string
    {
        // Closure::bind($fn, $obj, $scope?) → a copy of $fn's env with the
        // `$this` slot rebound to $obj (scope resolved by class_id dispatch).
        if (\strtolower(\ltrim($n->class, '\\')) === 'closure' && $n->method === 'bind'
            && \count($n->args) >= 2) {
            return $this->emitClosureRebind($n->args[0], $n->args[1]);
        }
        // Enum built-in `cases()` — a list of every case in declaration order.
        // An enum value is carried as its ordinal, so the list is [0..N-1] with
        // element type obj<Enum> (typed in InferTypes::inferStaticCall).
        if (isset($this->enums[$n->class]) && $n->method === 'cases'
            && \count($n->args) === 0) {
            return $this->emitEnumCases($n->class);
        }
        // Backed-enum `from($v)` / `tryFrom($v)` — value→case lookup.
        if (isset($this->enums[$n->class]) && \count($n->args) === 1
            && ($n->method === 'from' || $n->method === 'tryFrom')) {
            return $this->emitEnumFrom($n->class, $n->args[0], $n->method === 'tryFrom');
        }
        // Method overloading: an unresolved static method on a class that
        // defines __callStatic reroutes to `Class::__callStatic('name', [args])`.
        if ($this->resolveMethodClass($n->class, $n->method) === ''
            && $this->resolveMethodClass($n->class, '__callStatic') !== '') {
            $elems = [];
            foreach ($n->args as $a) { $elems[] = new \Compile\Mir\ArrayElement_(null, $a); }
            $argsArr = new \Compile\Mir\ArrayLit($elems, Type::vec(Type::cell()));
            $nameNode = new \Compile\Mir\StringConst($n->method, Type::string_());
            $call = new \Compile\Mir\StaticCall_($n->class, '__callStatic', [$nameNode, $argsArr], $n->type);
            return $this->emitStaticCall($call);
        }
        $out = '';
        $argList = '';
        $first = true;
        $argTemps = [];
        /** @var string[] tagged cell arg temps to drop after the call */
        $cellArgTemps = [];
        /** @var string[] fresh rc arg temps, with the flavor each is released by */
        $rcArgRegs = [];
        $rcArgFlavs = [];
        /** @var array<int,array{0:Node,1:string}> boxed cell args to drop after the call */
        $cellBoxDrops = [];
        $reboxSlots = [];
        $reboxTmps = [];
        $cls = $this->resolveMethodClass($n->class, $n->method);
        if ($cls === '') { $cls = $n->class; }
        // Nothing defines it — anywhere. The INSTANCE path has answered this
        // with php's own runtime Error since the tier-2 link
        // ({@see methodHasNoImpl}); the STATIC path named its callee on faith,
        // so the module carried a symbol with no definition and clang failed
        // the whole build over a branch that may never run.
        //
        // `self::assertThat(…)` inside symfony/framework-bundle's
        // BrowserKitAssertionsTrait is the tier-4 witness: the name comes from
        // PHPUnit's Assert, which `--no-dev` leaves out, and `self::` binds to
        // the USING class — so the module asked for
        // `KernelTestCase::assertThat` and 46 IR parts each failed with
        // `use of undefined value`.
        //
        // Same policy as the undefined-FUNCTION traps the build already
        // reports: php raises when the call is REACHED, so the build must not
        // die for it.
        if ($this->staticMethodHasNoImpl($n->class, $n->method)) {
            $name = $cls !== '' ? $cls : ($n->class !== '' ? $n->class : 'object');
            $thr = new \Compile\Mir\Call(
                '__mir_throw_error',
                [new \Compile\Mir\StringConst(
                    'Call to undefined method ' . $name . '::' . $n->method . '()',
                    Type::string_())],
                Type::cell(),
            );
            return $out . $this->emitNode($thr);
        }
        // Late static binding: route to the per-descendant specialisation
        // matching the called class (`$n->staticClass`) when one exists.
        $lsbScope = $n->staticClass !== '' ? $n->staticClass : $n->class;
        $target = $this->lsbTarget($cls, $n->method, $lsbScope);
        // By-ref mask of the resolved callee. Static-call args already align
        // with params (a selfish instance call prepends `$this` at lowering),
        // so arg index `ai` maps to param `ai` — forward the slot address for
        // a by-ref param instead of the dereferenced value.
        $mask = $this->sigs->refParams[$cls . '__' . $n->method] ?? [];
        $ptypes = $this->sigs->paramTypes[$cls . '__' . $n->method] ?? [];
        $ahmask = $this->sigs->arrayHintedParams[$cls . '__' . $n->method] ?? [];
        $tmask = $this->sigs->taggedParams[$cls . '__' . $n->method] ?? [];
        $cellBoxSlots = [];
        $cellBoxTmps = [];
        $cellBoxTypes = [];
        $ai = 0;
        $refSlotDrops = '';
        $spreadPack = '';
        $out .= $this->trampBindPrepare($this->faCallArgs($target, $n->args), $mask, 0, $ptypes, true, $cls . '__' . $n->method);
        foreach ($this->faCallArgs($target, $n->args) as $a) {
            // `Cls::m(...$arr)`: expand across the method's declared params
            // (a static call has no implicit `$this`, so arg `ai` is param `ai`).
            if ($a->kind === Node::KIND_SPREAD) {
                $out .= $this->emitSpreadOperand($a->operand);
                $arr = $this->lastValue;
                $spreadPack = $arr;
                $elemType = $a->operand->type->element ?? null;
                [$sir, $sregs] = $this->emitSpreadFill($arr, $ai, $ptypes, $tmask, $elemType,
                                                       $cls . '__' . $n->method, $a->operand->type);
                $out .= $sir;
                foreach ($sregs as $rg) {
                    if (!$first) { $argList .= ', '; }
                    $first = false;
                    $argList .= 'i64 ' . $rg;
                }
                $ai = \count($ptypes);
                continue;
            }
            if (!$first) { $argList .= ', '; }
            $first = false;
            if ($this->argIsByRef($mask, $ai, $a) && $this->isByRefAddressable($a)
                && $this->byRefNeedsCellUnbox($a, $ptypes, $ai)
            ) {
                // Cell lvalue → raw-payload by-ref param; see
                // emitByRefCellUnboxArg. A vivified out-variable is exactly this.
                $out .= $this->emitByRefCellUnboxArg($a, $ptypes[$ai] ?? null, $this->byRefArgErrCtx($cls . '__' . $n->method, $ai));
                $argList .= 'i64 ' . $this->lastValue;
                $reboxSlots[] = $this->refBoxSlot;
                $reboxTmps[] = $this->refBoxTmp;
            } elseif ($this->argIsByRef($mask, $ai, $a) && $this->isByRefAddressable($a)
                && $this->byRefNeedsCellBox($a, $ptypes, $ai)
            ) {
                // Raw lvalue → `mixed &$var` param; see emitByRefCellBox.
                $out .= $this->emitByRefCellBox($a);
                $argList .= 'i64 ' . $this->lastValue;
                $cellBoxSlots[] = $this->refBoxSlot;
                $cellBoxTmps[] = $this->refBoxTmp;
                $cellBoxTypes[] = $a->type;
            } elseif ($this->argIsByRef($mask, $ai, $a)) {
                $out .= $this->emitByRefArg($a);
                $argList .= 'i64 ' . $this->lastValue;
            } elseif ($mask[$ai] ?? false) {
                $out .= $this->emitRefValueSlot($a, $ptypes[$ai] ?? null, $n->srcArgc, $ai, $ahmask[$ai] ?? false,
                    $cls . '__' . $n->method, $ai);
                $argList .= 'i64 ' . $this->lastValue;
                $refSlotDrops .= $this->lastRefSlotDrop;
            } elseif (($tmask[$ai] ?? false) && $a->type->kind !== Type::KIND_CELL) {
                // Tagged (mixed/union) param: NaN-box the arg by its static type.
                $out .= $this->emitArgCollectingLitElems($a, null, false);
                $this->cellifyMoveBlocked = true;
                $out .= $this->boxToCell($a->type, $a);
                $this->cellifyMoveBlocked = false;
                $argList .= 'i64 ' . $this->lastValue;
                // What the box left behind is the CALLER's — a rebuilt cell
                // array or a re-tagged string ({@see EmitLlvmCalls::emitCall},
                // same arm).
                $cellBoxDrops[] = [$a, $this->lastValue];
            } else {
                $litMark = \count($this->litElemDropRegs);
                $out .= $this->emitArgCollectingLitElems($a, $ptypes[$ai] ?? null);
                $out .= $this->coerceToI64();
                // A fresh CELL temp is dropped by its TAGGED word ({@see
                // EmitLlvmCalls::emitCall}, same arm).
                $cellTmp = $this->isFreshCellTemp($a);
                if ($cellTmp) { $cellArgTemps[] = $this->lastValue; }
                $out .= $this->unboxCellArg($a, $ptypes, $ai, $ahmask);
                $cso = $this->takeCellStrArgOwn();
                if ($cso !== '') { $argTemps[] = $cso; }
                $argList .= 'i64 ' . $this->lastValue;
                if ($cellTmp) {
                    // ★ ALREADY released — by the TAGGED word recorded above.
                    // `freshRcArgFlavor` answers 'cell' for this very node, so
                    // asking it here as well dropped one temp TWICE. The arms
                    // are EXCLUSIVE, exactly as {@see EmitLlvmCalls::emitCall}
                    // spells them; written as three independent `if`s they
                    // freed the string a task had just returned, and
                    // `async_sleep_transparent` printed `results:` where php
                    // prints `results: a,b,c` — 11 async/http cases from one
                    // missing `elseif`.
                } elseif ($this->takeScalarStrArgTemp() || $this->isFreshStringTemp($a)) {                    $argTemps[] = $this->lastValue;
                } else {
                    // …and the rc temp, on the terms the CONSTRUCTOR path
                    // ({@see emitNew}) and the free-function one ({@see
                    // EmitLlvmCalls::emitCall}) have always taken it: a fresh
                    // obj / vec / assoc handed to a callee that only BORROWS it
                    // has no other owner, so nothing gave its +1 back.
                    //
                    // A STATIC factory is how the whole AST is built —
                    // `Stmt::block_($p->parseBlock(), $line)` — which is why
                    // every `Parser\Ast\*` and `Compile\Mir\*` class freed ZERO
                    // objects while `Lexer\Token`, built with `new`, freed 93.5%.
                    $rf = (\Compile\Debug::$rcCtorArgTemp
                        && \str_contains(\Compile\Debug::$rcArgTemp, 's'))
                        ? $this->freshRcArgFlavor($a) : '';
                    if ($rf !== '') {
                        $rcArgRegs[] = $this->lastValue;
                        $rcArgFlavs[] = $this->coOwnedArgFlavor($rf, $ptypes, $mask, $ai);
                    }
                    $this->takeLitElemDrops($litMark, $rf !== '', $rcArgRegs, $rcArgFlavs, $this->lastValue);
                }
                $this->takeLitElemDrops($litMark, false, $rcArgRegs, $rcArgFlavs);
            }
            $ai = $ai + 1;
        }
        $this->trampArgNodes = [];
        $this->trampArgRegs = [];
        $out .= $this->surplusArgEffects($target, $n->args);
        // Catch-all default pad (mirrors emitMethodCall); a static call is
        // usually lower-filled, but an unresolved-at-lowering callee may
        // arrive short — never leave a trailing optional unset.
        $out .= $this->emitDefaultArgPad($cls . '__' . $n->method, $ai, !$first);
        $argList .= $this->lastPadArgs;
        $padDrops = $refSlotDrops . $this->lastPadDrops;
        $btName = '';
        $btPushIr = '';
        if ($this->rt->needsBacktrace) {
            $btName = $n->class . '::' . $n->method;
            $btPushIr = $this->btPush($btName, $n->line);
        }
        // `parent::m(...$a)` carries `$this` in the args: not one the source passed, so a spread must not count it.
        $recv = ($this->sigs->paramNames[$target][0] ?? '') === 'this' ? 1 : 0;
        $faIr = $this->faPush($target, $n->srcArgc, \array_slice($n->args, $recv), $recv, $spreadPack);
        // The call's own temps are listed for an unwind, which skips the releases below.
        [$tmpIr, $tmpHeld] = $this->ehTmpPushAll($rcArgRegs, $rcArgFlavs);
        $out .= $tmpIr;
        $tmpFrom = \strlen($out);
        $reg = $this->ssa->allocReg();
        $sfaInline = null;
        if ($target === 'SplFixedArray__offsetSet' && $faIr === '') {
            // The in-place store calls nothing, so the backtrace frame belongs
            // to the call arm alone: pushed and popped around every store it
            // was 6% of php-cs-fixer's insertSlices loop.
            $callReg = $this->ssa->allocReg();
            $sfaInline = $this->fixedArraySetInline($argList,
                $btPushIr
                . '  ' . $callReg . ' = call i64 @manticore_' . $this->mangle($target) . '(' . $argList . ")\n"
                . ($btName !== '' ? $this->btPop() : ''),
                $callReg, $reg);
        }
        if ($sfaInline !== null) {
            $out .= $sfaInline;
        } else {
            $out .= $btPushIr . $faIr;
            $out .= '  ' . $reg . ' = call i64 @manticore_' . $this->mangle($target)
                  . '(' . $argList . ")\n";
            if ($btName !== '') { $out .= $this->btPop(); }
        }
        if ($tmpHeld > 0) { $out = \substr($out, 0, $tmpFrom) . $this->ehTmpMarkCalls(\substr($out, $tmpFrom)); }
        $out .= $padDrops;
        $out .= $this->emitByRefCellRebox($reboxSlots, $reboxTmps);
        // By-ref return (`static function &m()`): the callee yields the slot
        // ADDRESS; deref in value context (keep raw under rawRefCall, RefBind),
        // before the releases: the address may point into an argument.
        if (($this->sigs->returnsByRef[$target] ?? false) && !$this->rawRefCall) {
            $out .= $this->byRefReturnReadIr($reg, $this->sigs->returnType[$target] ?? $n->type);
            $reg = $this->lastValue;
        }
        $out .= $this->freeStrArgTemps($argTemps);
        foreach ($cellArgTemps as $ct) { $out .= $this->rcReleaseReg($ct, 'cell'); }
        $rci = 0;
        foreach ($rcArgRegs as $rg) {
            $out .= $this->rcReleaseReg($rg, $rcArgFlavs[$rci]);
            $rci = $rci + 1;
        }
        $out .= $this->ehTmpPop($tmpHeld);
        foreach ($cellBoxDrops as $cbd) {
            $out .= $this->cellBoxTempDrop($cbd[0]->type, $cbd[1], $cbd[0]);
        }
        $ci = 0;
        foreach ($cellBoxTmps as $ctmp) {
            $out .= $this->emitByRefCellWriteBack($ctmp, $cellBoxSlots[$ci], $cellBoxTypes[$ci]);
            $ci = $ci + 1;
        }
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        if ($n->type->kind === Type::KIND_FLOAT) {
            $regF = $this->ssa->allocReg();
            $out .= '  ' . $regF . ' = bitcast i64 ' . $reg . " to double\n";
            $this->lastValue = $regF;
            $this->lastValueType = 'double';
        }
        if ($n->type->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
        }
        return $out;
    }

    /**
     * `$class` plus every class that (transitively) extends it. Used to
     * enumerate the runtime types that could reach a virtual call site.
     *
     * @return string[]
     */
    private function selfAndDescendants(string $class): array
    {
        if ($class === '') { return []; }
        if (isset($this->selfDescendantsCache[$class])) {
            return $this->selfDescendantsCache[$class];
        }
        $result = [$class];
        // Iterate values + use `$cd->name` (self-host assoc-key foreach
        // yields i64, which would push garbage descendant names).
        foreach ($this->classes as $cd) {
            $nm = $cd->name;
            if ($nm === $class) { continue; }
            // classIsA also follows the ORIGIN edge, so a reified specialization
            // counts as a descendant of the generic class it specializes — which
            // is what puts it in the dispatch switch of an erased receiver.
            if ($cd->originClass !== '' && $this->classIsA($nm, $class)) {
                $result[] = $nm;
                continue;
            }
            $c = $cd->parent;
            while ($c !== '') {
                if ($c === $class) { $result[] = $nm; break; }
                $pc = $this->classes[$c] ?? null;
                $c = $pc !== null ? $pc->parent : '';
            }
        }
        $this->selfDescendantsCache[$class] = $result;
        return $result;
    }

    /**
     * Re-coerce the shared dispatch argument list for ONE arm, and leave the
     * arm's list in {@see $vdArmList}. Returns the fixup IR to emit inside that
     * arm's block (empty when the arm already agrees).
     *
     * The call site coerces its arguments once, against the FALLBACK's
     * signature. Candidates reached through an ERASED receiver are matched by
     * method NAME, so they can be entirely unrelated classes whose parameter
     * REPRS differ — a raw `string` in one, a `string|int` CELL in another. The
     * arm that disagrees then reads the other's representation.
     *
     * Re-coercion runs from the repr the site ACTUALLY emitted, never from the
     * fallback's declared type: symfony reaches `InputDefinition::hasArgument`
     * (`string|int`) through a fallback declaring plain `string`, so boxing
     * `$c - 1` by the declaration tagged an int -1 as a POINTER and the callee
     * dereferenced 0xffffffffffff.
     *
     * Only the cell-vs-raw axis is fixed here: that is the one that mis-reads a
     * value outright. An UNKNOWN on either side is left alone — there is nothing
     * to box by, and guessing is what put a raw pointer in a cell slot before.
     *
     * @param array<int, Type> $srcTypes the repr each arg was emitted in
     * @param array<int, Type> $cTypes   this arm's own signature
     */
    /** Set while an arm for a STATIC method is built: its params have no `$this` at index 0. */
    private bool $vdArmStatic = false;
    /** The dispatching site is a METHOD call: its list starts with the receiver word. */
    private bool $vdRecvSite = false;

    /** Is `$sym` (`Cls__m`) a static method? */
    private function symIsStaticMethod(string $sym): bool
    {
        for ($p = \strpos($sym, '__'); $p !== false && $p > 0; $p = \strpos($sym, '__', $p + 1)) {
            $cls = \substr($sym, 0, $p);
            if (isset($this->classes[$cls])) { return $this->holderIsStaticMethod($cls, \substr($sym, $p + 2)); }
        }
        return false;
    }

    /**
     * {@see vdArmArgsInner}, and for an arm whose callee is STATIC — a `[$o, 'm']` callable or an
     * erased `$o->m()` that names a static method — the site's receiver word is dropped and every
     * index shifts down by one: the static symbol takes no `$this`, and handing it one shifted
     * each argument into the next parameter.
     * @param array<int, ?Type> $srcTypes
     * @param array<int, Type> $cTypes
     */
    private function vdArmArgs(string $argList, array $srcTypes, array $cTypes, string $sym = ''): string
    {
        if ($sym === '' || !$this->vdRecvSite || $this->vdArmStatic || !$this->symIsStaticMethod($sym)) {
            return $this->vdArmArgsInner($argList, $srcTypes, $cTypes, $sym);
        }
        $parts = \explode(', ', $argList);
        \array_shift($parts);
        $st = [];
        foreach ($srcTypes as $i => $t) { if ($i > 0) { $st[$i - 1] = $t; } }
        $oldWiden = $this->vdWiden;
        $oldAddr = $this->vdAddrLoad;
        $oldSite = $this->vdSiteArgc;
        $w = [];
        foreach ($oldWiden as $i => $t) { if ($i > 0) { $w[$i - 1] = $t; } }
        $a = [];
        foreach ($oldAddr as $i => $t) { if ($i > 0) { $a[$i - 1] = $t; } }
        $this->vdWiden = $w;
        $this->vdAddrLoad = $a;
        if ($oldSite > 0) { $this->vdSiteArgc = $oldSite - 1; }
        $this->vdArmStatic = true;
        $r = $this->vdArmArgsInner(\implode(', ', $parts), $st, $cTypes, $sym);
        // Only a spread tail followed the receiver: its words were appended `, i64 …`.
        if (\str_starts_with($this->vdArmList, ', ')) { $this->vdArmList = \substr($this->vdArmList, 2); }
        $this->vdArmStatic = false;
        $this->vdWiden = $oldWiden;
        $this->vdAddrLoad = $oldAddr;
        $this->vdSiteArgc = $oldSite;
        return $r;
    }

    /**
     * @param array<int, ?Type> $srcTypes
     * @param array<int, Type> $cTypes
     */
    private function vdArmArgsInner(string $argList, array $srcTypes, array $cTypes, string $sym = ''): string
    {
        // An address the site passed for a param another candidate takes by reference: an arm
        // that takes it by value reads the value through it.
        $pre = '';
        $post = '';
        if ($this->vdWiden !== [] && $sym !== '') {
            $wp = \explode(', ', $argList);
            $wm = $this->sigs->refParams[$sym] ?? [];
            $wpt = $this->sigs->paramTypes[$sym] ?? [];
            foreach ($this->vdWiden as $wi => $wt) {
                if (!isset($wp[$wi])) { continue; }
                if ($wm[$wi] ?? false) {
                    // By-ref arm, raw caller slot, `mixed &$p`: lend a boxed scratch cell, read it back.
                    $pt = $wpt[$wi] ?? null;
                    $ck = $wt->kind;
                    if ($pt !== null && $pt->kind === Type::KIND_CELL
                        && ($ck === Type::KIND_INT || $ck === Type::KIND_BOOL || $ck === Type::KIND_FLOAT
                            || $ck === Type::KIND_STRING || $ck === Type::KIND_NULL || $ck === Type::KIND_OBJ
                            || $wt->isArray())) {
                        $slotAddr = \substr($wp[$wi], 4);
                        $sp = $this->ssa->allocReg();
                        $rv = $this->ssa->allocReg();
                        $pre .= '  ' . $sp . ' = inttoptr i64 ' . $slotAddr . " to ptr\n";
                        $pre .= '  ' . $rv . ' = load i64, ptr ' . $sp . "\n";
                        $this->lastValue = $rv;
                        $this->lastValueType = 'i64';
                        if ($ck === Type::KIND_FLOAT) {
                            $fb = $this->ssa->allocReg();
                            $pre .= '  ' . $fb . ' = bitcast i64 ' . $rv . " to double\n";
                            $this->lastValue = $fb;
                            $this->lastValueType = 'double';
                        }
                        $pre .= $wt->isArray() ? $this->boxToCell($wt) : $this->boxToCellShallow($wt);
                        $tmp = $this->ssa->allocReg();
                        $ta = $this->ssa->allocReg();
                        $pre .= '  ' . $tmp . " = alloca i64\n";
                        $pre .= '  store i64 ' . $this->lastValue . ', ptr ' . $tmp . "\n";
                        $pre .= '  ' . $ta . ' = ptrtoint ptr ' . $tmp . " to i64\n";
                        $post .= $this->emitByRefCellWriteBack($tmp, $slotAddr, $wt);
                        $wp[$wi] = 'i64 ' . $ta;
                    } elseif ($pt !== null && $ck === Type::KIND_CELL && $pt->isArray()) {
                        // By-ref arm with a raw array param, cell slot: lend the unboxed buffer, box what it left.
                        $slotAddr = \substr($wp[$wi], 4);
                        $sp = $this->ssa->allocReg();
                        $rv = $this->ssa->allocReg();
                        $pre .= '  ' . $sp . ' = inttoptr i64 ' . $slotAddr . " to ptr\n";
                        $pre .= '  ' . $rv . ' = load i64, ptr ' . $sp . "\n";
                        $this->lastValue = $rv;
                        $this->lastValueType = 'i64';
                        $pre .= $this->unboxCellToType($pt) . $this->coerceToI64();
                        $tmp = $this->ssa->allocReg();
                        $ta = $this->ssa->allocReg();
                        $pre .= '  ' . $tmp . " = alloca i64\n";
                        $pre .= '  store i64 ' . $this->lastValue . ', ptr ' . $tmp . "\n";
                        $pre .= '  ' . $ta . ' = ptrtoint ptr ' . $tmp . " to i64\n";
                        $bp = $this->ssa->allocReg();
                        $bv = $this->ssa->allocReg();
                        $bc = $this->ssa->allocReg();
                        $bs = $this->ssa->allocReg();
                        $post .= '  ' . $bv . ' = load i64, ptr ' . $tmp . "\n"
                            . '  ' . $bp . ' = inttoptr i64 ' . $bv . " to ptr\n"
                            . '  ' . $bc . ' = call i64 @__manticore_box_array(ptr ' . $bp . ")\n"
                            . '  ' . $bs . ' = inttoptr i64 ' . $slotAddr . " to ptr\n"
                            . '  store i64 ' . $bc . ', ptr ' . $bs . "\n";
                        $wp[$wi] = 'i64 ' . $ta;
                    }
                    continue;
                }
                $wptr = $this->ssa->allocReg();
                $wval = $this->ssa->allocReg();
                $pre .= '  ' . $wptr . ' = inttoptr i64 ' . \substr($wp[$wi], 4) . " to ptr\n";
                $pre .= '  ' . $wval . ' = load i64, ptr ' . $wptr . "\n";
                $wp[$wi] = 'i64 ' . $wval;
                $srcTypes[$wi] = $wt;
            }
            $argList = \implode(', ', $wp);
        }
        if ($this->vdAddrLoad !== [] && $sym !== '') {
            $lp = \explode(', ', $argList);
            $lm = $this->sigs->refParams[$sym] ?? [];
            foreach ($this->vdAddrLoad as $li => $lt) {
                if (($lm[$li] ?? false) || !isset($lp[$li]) || !isset($this->sigs->paramTypes[$sym][$li])) { continue; }
                $lptr = $this->ssa->allocReg();
                $lval = $this->ssa->allocReg();
                $pre .= '  ' . $lptr . ' = inttoptr i64 ' . \substr($lp[$li], 4) . " to ptr\n";
                $pre .= '  ' . $lval . ' = load i64, ptr ' . $lptr . "\n";
                $lp[$li] = 'i64 ' . $lval;
                $srcTypes[$li] = $lt;
            }
            $argList = \implode(', ', $lp);
        }
        $r = $pre . $this->vdArmArgsBase($argList, $srcTypes, $cTypes, $sym);
        $this->vdArmDrops .= $post;
        return $r;
    }

    /** @var array<int, Type> params the site passed by address for another candidate's by-ref */
    private array $vdWiden = [];
    /** @var array<int, Type> params passed by address for the fallback's by-ref, by what the address holds */
    private array $vdAddrLoad = [];

    /** Param indices any candidate of an erased / union receiver takes by reference.
     *  @return array<int, bool> */
    private function siteRefUnion(Type $rt, string $method, bool $anyArmType = false): array
    {
        $cls = [];
        if ($rt->kind === Type::KIND_UNION) {
            foreach ($rt->atoms as $atom) {
                foreach ($this->selfAndDescendants($atom->class ?? '') as $d) { $cls[] = $d; }
            }
        } else {
            foreach ($this->methodHolders($method) as $cn => $_decl) { $cls[] = $cn; }
        }
        $u = [];
        $typed = [];
        foreach ($cls as $c) {
            $t = $this->resolveMethodClass($c, $method);
            if ($t === '') { continue; }
            foreach ($this->sigs->refParams[$t . '__' . $method] ?? [] as $i => $b) {
                if ($b) { $u[$i] = true; }
            }
            // Only an UNTYPED / mixed slot is a repr every arm can read back from the address: an
            // arm with a concrete param type keeps the coercion the site makes for the fallback.
            foreach ($this->sigs->paramTypes[$t . '__' . $method] ?? [] as $i => $pt) {
                if ($pt->kind !== Type::KIND_CELL && $pt->kind !== Type::KIND_UNKNOWN) { $typed[$i] = true; }
            }
        }
        if ($anyArmType) { return $u; }
        foreach ($typed as $i => $_t) { unset($u[$i]); }
        return $u;
    }

    /** The site's arguments are as written ({@see MethodCall_::$argsUnbound}): lowering could
     *  not name the method, so a VARIADIC arm still has to pack its trailing arguments. */
    private bool $vdUnbound = false;

    /**
     * @param array<int, ?Type> $srcTypes
     * @param array<int, Type> $cTypes
     */
    private function vdArmArgsBase(string $argList, array $srcTypes, array $cTypes, string $sym = ''): string
    {
        if (!$this->vdUnbound || $sym === '' || $this->spreadTail !== null) {
            return $this->vdArmArgsCore($argList, $srcTypes, $cTypes, $sym);
        }
        $packed = $this->vdArmPackVariadic($argList, $srcTypes, $sym);
        if ($packed === null) { return $this->vdArmArgsCore($argList, $srcTypes, $cTypes, $sym); }
        [$pl, $pt, $ir, $drop, $site] = $packed;
        $oldSite = $this->vdSiteArgc;
        $this->vdSiteArgc = $site;
        $ir .= $this->vdArmArgsCore($pl, $pt, $cTypes, $sym);
        $this->vdSiteArgc = $oldSite;
        $this->vdArmDrops .= $drop;
        return $ir;
    }

    /**
     * The arm's trailing arguments — written past the fixed params of a variadic `$sym` —
     * as the ONE vec it takes. Each element is co-owned by the pack, which the arm
     * releases after the call. null when `$sym` takes no by-value variadic, or a
     * written argument's repr is unknown.
     *
     * @param array<int, Type> $srcTypes
     * @return array{0:string,1:array<int,Type>,2:string,3:string,4:int}|null
     */
    private function vdArmPackVariadic(string $argList, array $srcTypes, string $sym): ?array
    {
        $pts = $this->sigs->paramTypes[$sym] ?? [];
        $vi = \count($pts) - 1;
        if ($vi < ($this->vdArmStatic ? 0 : 1) || !($this->sigs->variadicParams[$sym][$vi] ?? false)
            || ($this->sigs->refParams[$sym][$vi] ?? false)) { return null; }
        $parts = \explode(', ', $argList);
        $site = \count($parts);
        if ($this->vdSiteArgc > 0 && $this->vdSiteArgc < $site) { $site = $this->vdSiteArgc; }
        if ($site < $vi) { return null; }
        $elem = $pts[$vi]->element ?? null;
        if ($elem === null || $elem->kind === Type::KIND_UNKNOWN) { $elem = Type::cell(); }
        for ($i = $vi; $i < $site; $i = $i + 1) {
            $src = $srcTypes[$i] ?? null;
            if ($src === null || $src->kind === Type::KIND_UNKNOWN || !\str_starts_with($parts[$i], 'i64 ')) { return null; }
        }
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $out = '';
        $arr = $this->ssa->allocReg();
        $out .= '  ' . $arr . ' = call ptr @__mir_array_alloc(i64 ' . (string)\max(1, $site - $vi) . ")\n";
        for ($i = $vi; $i < $site; $i = $i + 1) {
            $src = $srcTypes[$i];
            $this->lastValue = \substr($parts[$i], 4);
            $this->lastValueType = 'i64';
            if ($src->kind !== Type::KIND_CELL) {
                if ($src->kind === Type::KIND_FLOAT) {
                    $fb = $this->ssa->allocReg();
                    $out .= '  ' . $fb . ' = bitcast i64 ' . $this->lastValue . " to double\n";
                    $this->lastValue = $fb;
                    $this->lastValueType = 'double';
                }
                $out .= $this->boxToCell($src) . $this->coerceToI64();
            }
            $out .= '  call void @__mir_cell_retain(i64 ' . $this->lastValue . ")\n";
            if ($elem->kind !== Type::KIND_CELL) {
                $out .= $this->unboxCellToType($elem);
                if ($this->lastValueType === 'double') {
                    $bc = $this->ssa->allocReg();
                    $out .= '  ' . $bc . ' = bitcast double ' . $this->lastValue . " to i64\n";
                    $this->lastValue = $bc;
                    $this->lastValueType = 'i64';
                }
                $out .= $this->coerceToI64();
            }
            $nx = $this->ssa->allocReg();
            $out .= '  ' . $nx . ' = call ptr @__mir_array_append(ptr ' . $arr . ', i64 ' . $this->lastValue . ")\n";
            $arr = $nx;
        }
        $eHint = $this->elementHintCodeForType($elem);
        if ($eHint !== null) { $out .= $this->emitElemHintStamp($arr, $eHint); }
        $ai = $this->ssa->allocReg();
        $out .= '  ' . $ai . ' = ptrtoint ptr ' . $arr . " to i64\n";
        $kept = [];
        $kt = [];
        for ($i = 0; $i < $vi; $i = $i + 1) {
            $kept[] = $parts[$i];
            if (isset($srcTypes[$i])) { $kt[$i] = $srcTypes[$i]; }
        }
        $kept[] = 'i64 ' . $ai;
        $kt[$vi] = $pts[$vi];
        return [\implode(', ', $kept), $kt, $out, $this->rcReleaseReg($ai, $this->discardReleaseFlavor(Type::vec($elem))), $vi + 1];
    }

    /**
     * @param array<int, ?Type> $srcTypes
     * @param array<int, Type> $cTypes
     */
    private function vdArmArgsCore(string $argList, array $srcTypes, array $cTypes, string $sym = ''): string
    {
        $this->vdArmList = $argList;
        // ARITY first, and OUTSIDE the repr early-return: a site that emitted no
        // per-argument types still hands every arm the fallback's list length.
        if (\count($cTypes) === 0 || \count($srcTypes) === 0) {
            $only = $this->vdArmArity(\explode(', ', $argList), $cTypes, $sym);
            return $only . $this->vdArmSpread($sym, $cTypes);
        }
        $parts = \explode(', ', $argList);
        $out = '';
        $changed = false;
        $n = \count($parts);
        $ahmask = $sym !== '' ? ($this->sigs->arrayHintedParams[$sym] ?? []) : [];
        $i = $this->vdArmStatic ? 0 : 1;   // index 0 is the implicit `$this`
        while ($i < $n) {
            $src = $srcTypes[$i] ?? null;
            $ct = $cTypes[$i] ?? null;
            // A bare-`array` param is `unknown` but reads a RAW array pointer
            // ({@see unboxCellArg}, same case).
            if ($src !== null && $ct !== null && $src->kind === Type::KIND_CELL
                && $ct->kind === Type::KIND_UNKNOWN && ($ahmask[$i] ?? false)
                && \str_starts_with($parts[$i], 'i64 ')) {
                $this->lastValue = \substr($parts[$i], 4);
                $this->lastValueType = 'i64';
                $out .= $this->unboxCellToType(Type::vec(Type::unknown())) . $this->coerceToI64();
                $parts[$i] = 'i64 ' . $this->lastValue;
                $changed = true;
            } elseif ($src !== null && $ct !== null
                && $src->kind !== Type::KIND_UNKNOWN && $ct->kind !== Type::KIND_UNKNOWN
                && \str_starts_with($parts[$i], 'i64 ')) {
                $srcCell = $src->kind === Type::KIND_CELL;
                $ctCell = $ct->kind === Type::KIND_CELL;
                // A RAW int/bool the site coerced for another candidate, read by an arm
                // declaring `string`: the word is a number, not a string pointer. Route it
                // through a cell so the arm gets the value php's coercion would give.
                $scalarToStr = !$srcCell && !$ctCell && $ct->kind === Type::KIND_STRING
                    && ($src->kind === Type::KIND_INT || $src->kind === Type::KIND_BOOL);
                if ($srcCell !== $ctCell || $scalarToStr) {
                    $this->lastValue = \substr($parts[$i], 4);
                    $this->lastValueType = 'i64';
                    if ($scalarToStr) {
                        $out .= $this->boxToCell($src) . $this->unboxCellToType($ct);
                    } else {
                        $out .= $ctCell ? $this->boxToCell($src) : $this->unboxCellToType($ct);
                    }
                    $out .= $this->coerceToI64();
                    $parts[$i] = 'i64 ' . $this->lastValue;
                    $changed = true;
                }
            }
            $i = $i + 1;
        }
        if ($changed) { $this->vdArmList = \implode(', ', $parts); }
        $out .= $this->vdArmArity($parts, $cTypes, $sym);
        return $out . $this->vdArmSpread($sym, $cTypes);
    }

    /**
     * Make the arm's list as LONG as this candidate's own signature — the other
     * half of {@see vdArmArgs}, and for the same reason: the shared list was
     * built for the FALLBACK.
     *
     * Candidates reached through an erased receiver are matched by NAME, so
     * their arities differ as freely as their reprs do. `$o->__construct()` on
     * an erased `$o` emitted ONE list sized for the widest candidate
     * (`Exception::__construct`, four parameters) and handed it to every arm, so
     * `Row::__construct($this, $tag = '-')` was called as `(…, %arg, 0, 0)`:
     * two arguments too many, and `$tag` taking a placeholder ZERO instead of
     * its default. That is what made pdo's `fetchObject('Row')` build a row
     * whose promoted `$tag` was the empty string — via `makeObject`'s
     * `$o->__construct()`.
     *
     * SHORT arm → default-pad it from the candidate's own declaration; LONG arm
     * → truncate, exactly as {@see EmitLlvm::faCallArgs} does for a direct call.
     * A spread arm is left to {@see vdArmSpread}, which fills against the same
     * signature.
     *
     * @param string[]         $parts  the arm's argument list, already re-coerced
     * @param array<int, Type> $cTypes this arm's own signature
     */
    private function vdArmArity(array $parts, array $cTypes, string $sym): string
    {
        $this->vdArmDrops = '';
        if ($sym === '' || $this->spreadTail !== null) { return ''; }
        $want = \count($this->sigs->paramTypes[$sym] ?? $cTypes);
        if ($want === 0) { return ''; }
        // Back to what the SITE wrote: the tail past that is the FALLBACK's
        // defaults, and this arm's own defaults are a different answer. Keeping
        // them is what handed `Row::__construct($tag = '-')` the placeholder
        // Exception::$message slot and left `$tag` empty.
        if ($parts === ['']) { $parts = []; }   // a static arm with no written argument
        $have = \count($parts);
        $site = $this->vdSiteArgc;
        if ($site > 0 && $site < $have) {
            $kept = [];
            $i = 0;
            while ($i < $site) { $kept[] = $parts[$i]; $i = $i + 1; }
            $parts = $kept;
            $have = $site;
        }
        if ($have === $want) {
            $this->vdArmList = \implode(', ', $parts);
            return '';
        }
        if ($have > $want) {
            // Still too long: a candidate narrower than the site's own call,
            // truncated as {@see EmitLlvm::faCallArgs} does for a direct call.
            $kept = [];
            $i = 0;
            while ($i < $want) { $kept[] = $parts[$i]; $i = $i + 1; }
            $this->vdArmList = \implode(', ', $kept);
            return '';
        }
        // A site whose argument count is known (receiver + written args)
        // raises php's ArgumentCountError for a required param it left out.
        $out = $this->emitDefaultArgPad($sym, $have, true);
        $this->vdArmList = \implode(', ', $parts) . $this->lastPadArgs;
        $this->vdArmDrops = $this->lastPadDrops;
        return $out;
    }

    /**
     * Append the pending `...$arr` tail to {@see $vdArmList}, expanded against
     * `$sym`'s OWN parameters — its arity, its tagged mask, its defaults. A
     * no-op when the call site had no spread.
     * @param array<int, Type> $cTypes
     */
    private function vdArmSpread(string $sym, array $cTypes): string
    {
        if ($this->spreadTail === null || $sym === '') { return ''; }
        $tail = $this->spreadTail;
        $ptypes = \count($cTypes) > 0 ? $cTypes : ($this->sigs->paramTypes[$sym] ?? []);
        $tmask = $this->sigs->taggedParams[$sym] ?? [];
        // Cleared across the fill: a default expression is lowered here too, and
        // a nested call must not inherit this site's pending tail.
        $this->spreadTail = null;
        $fill = $this->spreadFillHelper($sym, $tail[1], $ptypes, $tmask, $tail[2]);
        if ($fill !== null) {
            // Out of line, one body per callee: inline, every arm of an erased
            // `new $c(...$args)` carried its constructor's whole unpack — 165K IR
            // lines of one function over Laravel's 2 104 constructors.
            [$fsym, $cnt] = $fill;
            $buf = $this->ssa->allocReg();
            $out = '  ' . $buf . ' = alloca [' . (string)\max(1, $cnt) . " x i64]\n";
            if ($fill[2] !== '') {
                // The fill is the spread binder alone: called here with its own descriptor.
                $mr = $this->ssa->allocReg();
                $out .= '  ' . $mr . ' = call i64 ' . $fsym . '(ptr ' . $tail[0] . ', ptr ' . $fill[2] . ', ptr ' . $buf . ', ' . $fill[3] . ")\n";
            } else {
                $out .= '  call void ' . $fsym . '(ptr ' . $tail[0] . ', ptr ' . $buf . ")\n";
            }
            for ($i = 0; $i < $cnt; $i = $i + 1) {
                $gp = $this->ssa->allocReg();
                $rg = $this->ssa->allocReg();
                $out .= '  ' . $gp . ' = getelementptr inbounds i64, ptr ' . $buf . ', i64 ' . (string)$i . "\n";
                $out .= '  ' . $rg . ' = load i64, ptr ' . $gp . "\n";
                $this->vdArmList .= ', i64 ' . $rg;
            }
            $this->spreadTail = $tail;
            return $out;
        }
        [$out, $regs] = $this->emitSpreadFill($tail[0], $tail[1], $ptypes, $tmask, $tail[2], $sym);
        $this->spreadTail = $tail;
        foreach ($regs as $rg) { $this->vdArmList .= ', i64 ' . $rg; }
        return $out;
    }

    /** @var array<string, array{0: string, 1: int, 2: string, 3: string}|null> spread-fill shape => [symbol, register count, binder descriptor, binder site], null when it does not close */
    private array $spreadFillSyms = [];

    /**
     * `void (ptr arr, ptr out)`: {@see emitSpreadFill} for one callee as its own
     * function, the produced argument words stored to `out[0..n)`. Null when the
     * fill does not close over its own registers; the arm then fills inline.
     *
     * @param array<int, Type> $ptypes
     * @param array<int, bool> $tmask
     * @return array{0: string, 1: int, 2: string, 3: string}|null
     */
    private function spreadFillHelper(string $sym, int $first, array $ptypes, array $tmask, ?Type $elemType): ?array
    {
        $key = $sym . '|' . (string)$first . '|' . ($elemType === null ? '' : $elemType->exactString());
        foreach ($ptypes as $i => $pt) { $key .= '|' . (string)$i . ':' . $pt->exactString() . (($tmask[$i] ?? false) ? 't' : ''); }
        if (\array_key_exists($key, $this->spreadFillSyms)) { return $this->spreadFillSyms[$key]; }
        $fsym = '@' . $this->mirHelperSym($this->keyedHelperName('__mir_spfill_', $key));

        $oldSsa = $this->ssa;
        $oldLocals = $this->locals;
        $oldCf = $this->cf;
        $oldArena = $this->arena;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $oldPad = $this->lastPadArgs;
        $oldCellSinkOrd = $this->cellSinkOrd;
        $oldCellSinkFn = $this->cellSinkFnOverride;
        $oldCellProv = $this->cellProv;
        $this->ssa = new SsaBuilder();
        $this->ssa->reset();
        $this->resetCellGuardFrame();
        $this->cellSinkFnOverride = \ltrim($fsym, '@');
        $this->locals = new LocalSlots();
        $this->cf = new ControlFlow();
        $this->arena = new ArenaContext();

        [$body, $regs] = $this->emitSpreadFill('%arr', $first, $ptypes, $tmask, $elemType, $sym, null, '%out');
        $filled = $this->spreadBindFilled;
        $direct = $this->spreadBindDirect;
        foreach ($regs as $i => $rg) {
            $gp = $this->ssa->allocReg();
            $body .= '  ' . $gp . ' = getelementptr inbounds i64, ptr %out, i64 ' . (string)$i . "\n";
            $body .= '  store i64 ' . $rg . ', ptr ' . $gp . "\n";
        }
        $body .= "  ret void\n";
        $result = null;
        // A by-reference parameter is filled with the address of a slot of this frame,
        // which would not outlive the helper.
        if ($direct !== null) {
            $result = [$this->spreadBindHelper(), $filled, $direct[0], $direct[1]];
        } elseif ($this->irIsClosed($body) && !\str_contains($body, ' = alloca ')) {
            $this->dynamicMethodHelpers['spfill|' . $key] = 'define internal void ' . $fsym . "(ptr %arr, ptr %out) {\nentry:\n" . $body . "}\n\n";
            $result = [$fsym, $filled >= 0 ? $filled : \count($regs), '', ''];
        }

        $this->ssa = $oldSsa;
        $this->locals = $oldLocals;
        $this->cf = $oldCf;
        $this->arena = $oldArena;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        $this->lastPadArgs = $oldPad;
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;
        $this->spreadFillSyms[$key] = $result;
        return $result;
    }

    /**
     * Emit a class_id switch for a polymorphic method call. Returns the
     * IR and leaves the i64 result reg in `$this->vdResult` (avoids a
     * `&$out` accumulator — self-host drops by-ref writes). Args are
     * already evaluated into `$argList`; they dominate every case.
     *
     * @param string[]              $cands
     * @param array<string, string> $targets    candidate class → declaring class
     * @param array<string, bool>   $erasedSyms symbol → emitted-as-erased
     */
    /**
     * ONE dispatcher per distinct SHAPE, called — not spliced into every site.
     *
     * The body depends on nothing about the site except the receiver and the
     * arguments, which are what parameters are for. Everything else — the
     * candidate set, the callee each resolves to, the fallback, the boxing and
     * the per-arm re-coercion — is static metadata, so two sites agreeing on all
     * of it were emitting byte-identical blocks.
     *
     * They were not agreeing rarely. `Symfony\Flex\Flex::activate` carried
     * 16,515 of these switches in ONE function — 736,576 `vd.case` arms and
     * 1.03M `cid.*` binary-search blocks — for 419 MB of IR out of a 134-line
     * php body. It is the third instance of the same mistake in this file, after
     * `emitObjectVarsFn` and `emitErasedIfaceCall`.
     *
     * Out-lined only when every argument is already an `i64` operand: the per-arm
     * coercion in {@see vdArmArgs} matches on `i64 ` and would otherwise fire
     * inside the thunk where it did not fire at the site.
     * @param string[] $cands
     * @param array<string, string> $targets candidate class => declaring class
     * @param array<string, bool> $erasedSyms
     * @param array<int, ?Type> $argOutTypes
     */
    private function emitVirtualDispatch(string $thisArg, string $argList, array $cands, array $targets, string $fallback, string $method, bool $boxCell = false, array $erasedSyms = [], array $argOutTypes = []): string
    {
        $parts = \explode(', ', $argList);
        $n = \count($parts);
        $plain = true;
        foreach ($parts as $p) {
            if (!\str_starts_with($p, 'i64 ')) { $plain = false; break; }
        }
        if (!$plain || $n < 1 || \count($cands) < 2) {
            return $this->emitVirtualDispatchInline($thisArg, $argList, $cands, $targets,
                $fallback, $method, $boxCell, $erasedSyms, $argOutTypes);
        }
        // A pending `...$arr` is part of the shape: the pack comes in as one more
        // parameter and its first index and element type go in the key. Left out,
        // a spread site reused a plain site's thunk and dropped its tail — or the
        // body read the site's pack register and stayed inline — whichever came first.
        $tail = $this->spreadTail;
        $key = $this->virtualDispatchKey($n, $cands, $targets, $fallback, $method,
            $boxCell, $erasedSyms, $argOutTypes);
        if ($tail !== null) {
            $key .= '#sp' . (string)$tail[1] . ':' . ($tail[2] === null ? '-' : $tail[2]->exactString());
        }
        $sym = $this->vdSyms[$key] ?? '';
        if ($sym === '') {
            $sym = $this->mirHelperSym($this->keyedHelperName('__mir_vdisp_', $key));
            // Registered BEFORE the body is built: the body cannot reach this
            // shape again (it dispatches, it does not re-dispatch), but a
            // half-built registry is the one state that would emit two bodies
            // for one symbol.
            $this->vdSyms[$key] = $sym;
            $params = '';
            $thunkArgs = '';
            for ($i = 0; $i < $n; $i++) {
                if ($i > 0) { $params .= ', '; $thunkArgs .= ', '; }
                $params .= 'i64 %a' . (string)$i;
                $thunkArgs .= 'i64 %a' . (string)$i;
            }
            if ($tail !== null) {
                $params .= ', ptr %sp';
                $this->spreadTail = ['%sp', $tail[1], $tail[2]];
            }
            // Its own counters, not the requesting frame's: built on those, the body
            // took that frame's numbering and the frame lost registers only when it
            // happened to ask first, so an edit anywhere renumbered later functions.
            $oldSsa = $this->ssa;
            $oldCid = $this->classIdReg;
            $this->ssa = new SsaBuilder();
            $this->ssa->reset();
            $this->ssa->startAt(1000000000);
            $body = $this->emitVirtualDispatchInline('%a0', $thunkArgs, $cands, $targets,
                $fallback, $method, $boxCell, $erasedSyms, $argOutTypes);
            $this->spreadTail = $tail;
            $this->ssa = $oldSsa;
            $this->classIdReg = $oldCid;
            // ⚠ A body is only a function if it is CLOSED. Some arms reach
            // helpers that hand back a register the SITE created — a spread pack
            // is one — and moving that block into a thunk leaves the reference
            // dangling (`use of undefined value %r475`, pdo_sqlite_types). There
            // is no list of which shapes do it, so ASK the body: any `%rN` it
            // uses and does not define means this shape stays inline.
            if (!$this->irIsClosed($body . '  ret i64 ' . $this->vdResult . "\n")) {
                unset($this->vdSyms[$key]);
                return $this->emitVirtualDispatchInline($thisArg, $argList, $cands, $targets,
                    $fallback, $method, $boxCell, $erasedSyms, $argOutTypes);
            }
            $this->vdExtraBodies .= 'define linkonce_odr i64 @' . $sym . '(' . $params
                . ") noinline optnone {\nentry:\n" . $body
                . '  ret i64 ' . $this->vdResult . "\n}\n\n";
        }
        $r = $this->ssa->allocReg();
        $callArgs = 'i64 ' . $thisArg;
        for ($i = 1; $i < $n; $i++) { $callArgs .= ', ' . $parts[$i]; }
        if ($tail !== null) { $callArgs .= ', ptr ' . $tail[0]; }
        $this->vdResult = $r;
        return '  ' . $r . ' = call i64 @' . $sym . '(' . $callArgs . ")\n";
    }

    /**
     * Whether every `%rN` operand in `$ir` is defined inside `$ir`.
     *
     * A block that is legal spliced into its producer is not automatically legal
     * as a function: it may read a register the surrounding frame defined. The
     * check is textual and deliberately conservative — a name it cannot see the
     * definition of makes the shape stay inline, which is only ever a missed
     * saving.
     */
    private function irIsClosed(string $ir): bool
    {
        // `%rN = ...` at the start of a line is a definition (parameters are `%aN` and never
        // match); every other `%rN` is a use. The scan is PCRE's, not a per-byte PHP loop.
        if (\preg_match_all('/%r[0-9]+/', $ir, $used) === 0) { return true; }
        \preg_match_all('/^[ \t\r\f\v]*(%r[0-9]+) = /m', $ir, $defs);
        /** @var array<string, bool> $defined */
        $defined = [];
        foreach ($defs[1] as $d) { $defined[(string)$d] = true; }
        foreach ($used[0] as $u) {
            if (!isset($defined[(string)$u])) { return false; }
        }
        return true;
    }

    /**
     * Everything the dispatcher body depends on, as one string. Types enter by
     * their interned id, classes and symbols by name, in the order the arms are
     * emitted — two shapes that differ anywhere differ here.
     *
     * @param string[]              $cands
     * @param array<string, string> $targets
     * @param array<string, bool>   $erasedSyms
     * @param array<int, ?Type>     $argOutTypes
     */
    private function virtualDispatchKey(int $argc, array $cands, array $targets, string $fallback, string $method, bool $boxCell, array $erasedSyms, array $argOutTypes): string
    {
        $k = $method . '#' . $fallback . '#' . ($boxCell ? '1' : '0') . ($this->rawRefCall ? '&' : '') . '#' . (string)$argc;
        // What the SITE wrote, not just how many words the shared list has: a call that omitted
        // a defaulted argument (`newCollection()`) and one that passed it (`newCollection($m)`)
        // build the same-length list, but each arm pads/truncates against the written count.
        // Without it the second site reuses the first's thunk and gets the default.
        $k .= '#s' . (string)$this->vdSiteArgc . ($this->vdUnbound ? 'u' : '') . ($this->vdRecvSite ? 'r' : '');
        foreach ($cands as $c) {
            $t = $targets[$c] ?? '';
            $k .= '|' . $c . '>' . $t . (isset($erasedSyms[$t]) ? 'E' : '');
        }
        $k .= '@';
        for ($i = 0; $i < $argc; $i++) {
            $t = $argOutTypes[$i] ?? null;
            $k .= ($t === null ? '-' : $t->exactString()) . ',';
        }
        // The arms read an address differently from a value: two sites apart on it share no body.
        foreach ($this->vdWiden as $wi => $wt) { $k .= 'w' . (string)$wi . ':' . $wt->exactString() . ','; }
        foreach ($this->vdAddrLoad as $li => $lt) { $k .= 'l' . (string)$li . ':' . $lt->exactString() . ','; }
        return $k;
    }
    /**
     * A dispatch arm that called a `function &m()` holds the slot ADDRESS in `$reg`: value context reads a
     * copy here, per arm, since arms may differ and a cell-typed merge boxes each; `$r = &$o->m()`
     * (rawRefCall) keeps the address. Leaves the arm's result in lastValue.
     */
    private function derefByRefReturn(string $sym, string $reg): string
    {
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        if ($this->rawRefCall || !($this->sigs->returnsByRef[$sym] ?? false)) { return ''; }
        return $this->byRefReturnReadIr($reg, $this->sigs->returnType[$sym] ?? null);
    }

    /** A dispatch arm's result in a cell-typed call: an enum body returns its ordinal, and a cell holds the case singleton. */
    private function boxDispatchReturn(string $ev, ?Type $t): string
    {
        if ($t === null || !$this->isEnumType($t)) { return $this->boxRawValue($ev, $t); }
        $pp = '';
        $out = $this->emitEnumSingletonPtr((string)$t->class, $ev, $pp);
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @__manticore_box_object(ptr ' . $pp . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        $this->markCellBoxed($r);
        return $out;
    }

    /**
     * @param string[] $cands
     * @param array<string, string> $targets candidate class => declaring class
     * @param array<string, bool> $erasedSyms
     * @param array<int, ?Type> $argOutTypes
     */
    private function emitVirtualDispatchInline(string $thisArg, string $argList, array $cands, array $targets, string $fallback, string $method, bool $boxCell = false, array $erasedSyms = [], array $argOutTypes = []): string
    {
        $objp = $this->ssa->allocReg();
        $out = '  ' . $objp . ' = inttoptr i64 ' . $thisArg . " to ptr\n";
        $out .= $this->emitLoadClassId($objp);
        $cid = $this->classIdReg;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $endLabel = $this->ssa->allocLabel('vd.end');
        $defLabel = $this->ssa->allocLabel('vd.default');
        $caseMap = [];
        $bodies = '';
        // Group the candidates that produce the SAME arm before emitting any.
        //
        // An inherited method is the common case, not the exception: 27 classes
        // deriving from Exception/Error all resolve `getMessage` to one of two
        // symbols, and emitting one block each duplicated the call, the boxing
        // and the branch 27 times. LLVM lets many `i64 X, label %L` entries share
        // a destination, so the switch TABLE still names every class id while the
        // bodies collapse to one per distinct callee. This is the single biggest
        // IR-volume term at a megamorphic site — `__mc_ob_call`'s 312 dynamic-name
        // arms each carried a full copy of one of these switches.
        //
        // The key is everything the body depends on: the callee symbol, and — for
        // a cell-typed merge — the class whose DECLARED return type decides the
        // boxing. Two candidates agreeing on both emit byte-identical arms.
        /** @var array<string, string> arm key → block label */
        $armLabel = [];
        /** @var array<string, string> arm key → the candidate class to emit it from */
        $armCand = [];
        /** @var string[] arm keys, in first-seen order */
        $armOrder = [];
        // Dedupe on the CLASS ID as well as on the arm. The candidate list is
        // built from NAMES, and two of them can denote one runtime type — a
        // reified specialization counts as a descendant of the class it
        // specializes ({@see selfAndDescendants} follows the ORIGIN edge) — so
        // the same class_id reached the switch twice and clang rejected the
        // whole module with `duplicate case value`. Grouping by arm does NOT
        // subsume this: two names sharing a class_id can still resolve to
        // different arms, and each would emit its own case entry for that id.
        // The first name wins, matching the first-declarer rule the union path
        // already applies by name.
        $seenCid = [];
        foreach ($cands as $c) {
            $cd = $this->classes[$c] ?? null;
            if ($cd === null) { continue; }
            if (isset($seenCid[$cd->classId])) { continue; }
            $seenCid[$cd->classId] = true;
            $tgt = $targets[$c];
            $rtKey = '';
            if ($boxCell && !isset($erasedSyms[$tgt])) {
                $rtKey = $this->resolveMethodClass($c, $method);
            }
            $key = $tgt . '|' . $rtKey;
            if (!isset($armLabel[$key])) {
                $armLabel[$key] = $this->ssa->allocLabel('vd.case');
                $armCand[$key] = $c;
                $armOrder[] = $key;
            }
            $caseMap[$cd->classId] = $armLabel[$key];
        }
        $switch = $this->emitAdaptiveClassIdBranch($cid, $caseMap, $defLabel);
        /** @var string[] $bodyChunks */
        $bodyChunks = [];
        foreach ($armOrder as $key) {
            $c = $armCand[$key];
            $caseLabel = $armLabel[$key];
            $r = $this->ssa->allocReg();
            $bodyChunks[] = $caseLabel . ":\n";
            // The shared $argList was coerced ONCE, to the FALLBACK's signature.
            // Candidates reached through an erased receiver need not agree on it:
            // symfony's closure sees `Input::getArgument(string)` and
            // `InputDefinition::getArgument(string|int)` — six raw-string arms and
            // one CELL arm — so the single `cell_to_strptr` the call site emitted
            // handed the InputDefinition arm a raw pointer in a cell parameter.
            // Re-coerce per arm where the repr disagrees.
            $bodyChunks[] = $this->vdArmArgs($argList, $argOutTypes,
                                              $this->sigs->paramTypes[$targets[$c]] ?? [], $targets[$c]);
            $bodyChunks[] = '  ' . $r . ' = call i64 @manticore_' . $this->mangle($targets[$c])
                           . '(' . $this->vdArmList . ")\n";
            $bodyChunks[] = $this->derefByRefReturn($targets[$c], $r) . $this->vdArmDrops;
            $r = $this->lastValue;
            // Cell-typed result over candidates whose declared returns DISAGREE:
            // box each arm's raw return by its OWN return type so the merged value
            // is a uniform, self-describing cell (a mixed-repr raw merge would read
            // e.g. one arm's string pointer as an int). A candidate already
            // returning a cell passes through.
            if ($boxCell && !isset($erasedSyms[$targets[$c]])) {
                $rc = $this->resolveMethodClass($c, $method);
                $rt = ($rc !== '' ? ($this->sigs->returnType[$rc . '__' . $method] ?? null) : null);
                $bodyChunks[] = $this->boxDispatchReturn($r, $rt);
                $r = $this->lastValue;
            }
            $bodyChunks[] = '  store i64 ' . $r . ', ptr ' . $res . "\n";
            $bodyChunks[] = '  br label %' . $endLabel . "\n";
        }
        $out .= $switch . \implode('', $bodyChunks);
        unset($bodyChunks);
        $rd = $this->ssa->allocReg();
        $out .= $defLabel . ":\n";
        // The default arm is a candidate like any other — it too can declare a
        // repr the site did not emit.
        $out .= $this->vdArmArgs($argList, $argOutTypes,
                                 $this->sigs->paramTypes[$fallback] ?? [], $fallback);
        $out .= '  ' . $rd . ' = call i64 @manticore_' . $this->mangle($fallback)
              . '(' . $this->vdArmList . ")\n";
        $out .= $this->derefByRefReturn($fallback, $rd) . $this->vdArmDrops;
        $rd = $this->lastValue;
        if ($boxCell) {
            $out .= $this->boxDispatchReturn($rd, $this->sigs->returnType[$fallback] ?? null);
            $rd = $this->lastValue;
        }
        $out .= '  store i64 ' . $rd . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $endLabel . "\n";
        $out .= $endLabel . ":\n";
        $loaded = $this->ssa->allocReg();
        $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
        $this->vdResult = $loaded;
        return $out;
    }

    /**
     * A concrete-element array argument bound to a cell-element array param
     * (`mixed[]`) — the boundary that needs each element boxed. False for a
     * cell/unknown-element arg (already boxed / erased) or a non-array param.
     */
    private function cellArrayParamNeedsBoxing(?Type $param, Type $arg): bool
    {
        if ($param === null || !$param->isArray()) { return false; }
        $pe = $param->element;
        if ($pe === null || $pe->kind !== Type::KIND_CELL) { return false; }
        if (!$arg->isArray()) { return false; }
        $ae = $arg->element;
        return $ae !== null && $ae->kind !== Type::KIND_CELL && $ae->kind !== Type::KIND_UNKNOWN;
    }

    /**
     * The entry point of `$class::$method` a caller that knows only the erased
     * origin must use. For a reified specialization that is its erased thunk
     * (raw double in, tagged cell out); for every other class, the symbol it was
     * already given. Falls back to the raw entry if no thunk was emitted —
     * specializing did not move the ABI, so there is nothing to adapt.
     */
    private function erasedEntry(string $class, string $static, string $method, string $full): string
    {
        // The receiver's static type IS the specialization — the site speaks its
        // raw representation, so call the raw entry. This is also what keeps the
        // thunk itself from recursing: its body calls `$this->m()` on a
        // spec-typed `$this`, which lands here.
        if ($class === $static) { return $full; }
        $cd = $this->classes[$class] ?? null;
        if ($cd === null || $cd->originClass === '') { return $full; }
        $thunk = $class . '__' . $method . '$erased';
        return isset($this->sigs->paramTypes[$thunk]) ? $thunk : $full;
    }

    /**
     * Walk a class's parent chain to find the one that actually
     * declares `$method`. Returns '' when no ancestor declares it.
     */
    /**
     * Whether NOTHING in the compiled world can serve `$method` on a receiver
     * whose static type is `$class` — the question the DEFAULT dispatch arm was
     * answering on faith.
     *
     * Mirrors how the candidate set below is built, deliberately and in the same
     * order, so the predicate and the arms cannot disagree: a KNOWN class walks
     * its own chain, and an unknown or absent one (an interface, a `new $cls()`
     * union, a fully erased receiver) is served by any class that resolves the
     * name, which is exactly the scan the dispatch runs.
     *
     * Conservative on purpose — anything that might resolve makes it answer
     * FALSE. `__call` is not consulted here because both of its reroutes have
     * already run by the time this is asked.
     */
    private function staticMethodHasNoImpl(string $class, string $method): bool
    {
        if ($method === '') { return false; }
        // A bundled/library class may intentionally be signature-only in this
        // module. Its linked method is still a valid implementation; the
        // emitter must not replace the call with an undefined-method trap.
        $fqn = \ltrim($class, '\\') . '__' . $method;
        $wire = \Compile\SymbolName::mangle(\ltrim($class, '\\')) . '__' . $method;
        if (isset($this->sigs->paramTypes[$fqn]) || isset($this->sigs->paramTypes[$wire])) {
            return false;
        }
        $decl = $this->resolveMethodClass($class, $method);
        if ($decl === '') { return true; }
        return !$this->methodResolvesToBody($class, $method);
    }

    private function methodHasNoImpl(string $class, string $method): bool
    {
        if ($method === '') { return false; }
        if ($class !== '' && isset($this->classes[$class])) {
            if ($this->methodResolvesToBody($class, $method)) { return false; }
            // A DESCENDANT may declare it even when the base does not — the
            // switch arms are built from exactly this set.
            foreach ($this->selfAndDescendants($class) as $d) {
                if ($this->methodResolvesToBody($d, $method)) { return false; }
            }
            return true;
        }
        foreach ($this->classes as $cd) {
            if ($this->methodResolvesToBody($cd->name, $method)) { return false; }
        }
        return true;
    }

    /**
     * Whether `$class::$method` resolves to a method with an emitted BODY.
     *
     * A declaration is not an implementation. `$this->initializeBundles()`
     * inside symfony/dependency-injection's `abstract class AbstractKernel`
     * resolves to that class's own ABSTRACT declaration, and asking only
     * whether something declared the name answered yes — so the call was
     * emitted direct, to a symbol nothing defines and nothing declares, and
     * clang rejected the entire module with `use of undefined value`. Every
     * concrete Kernel lives in framework-bundle, a package the tier excludes;
     * with none of them compiled, no instance of the class can exist and the
     * call is unreachable, which is exactly what the undefined-method throw
     * says. When a concrete subclass IS compiled it answers here and the call
     * dispatches normally.
     *
     * `paramTypes` is the emitter's ground truth for "a body exists" — the
     * dispatch-arm builder drops candidates on this same test. The LSB target
     * is accepted too, since a late-static-bound method is emitted under its
     * specialised symbol.
     */
    private function methodResolvesToBody(string $class, string $method): bool
    {
        $d = $this->resolveMethodClass($class, $method);
        if ($d === '') { return false; }
        // paramTypes also contains signature-only/abstract declarations.  The
        // emitter's definedFns registry is the authoritative set of symbols
        // that actually have a body or an emitted external declaration.
        if ($this->hasEmittedFunction($d . '__' . $method)) { return true; }
        return $this->hasEmittedFunction($this->lsbTarget($d, $method, $class));
    }

    private function resolveMethodClass(string $class, string $method): string
    {
        $this->ensureMethodIndex();
        return $this->methodHoldersIdx[$method][$class] ?? '';
    }

    /**
     * Every class that resolves `$method`, in `$this->classes` order, mapped to
     * the class whose body it resolves to.
     *
     * The emitter asks "which classes answer `m`?" per CALL SITE — interface
     * dispatch, erased receivers, dynamic names, magic holders — and each asker
     * walked the whole class table: classes × sites parent-chain walks, 12 s of
     * php-cs-fixer's EmitLlvm in `__mir_array_index_find`.
     *
     * @return array<string, string>
     */
    /** Can `$holder`'s `$method` take `$argc` arguments (the receiver included)? */
    private function holderTakesArgs(string $holder, string $method, int $argc, bool $viaVariadic = true): bool
    {
        $key = $holder . '__' . $method;
        $n = \count($this->sigs->paramTypes[$key] ?? []);
        $vmask = $this->sigs->variadicParams[$key] ?? [];
        // …and that the call does not leave a REQUIRED one out: the site pads an
        // omitted param from this holder's signature, and a required one pads as
        // an unconditional ArgumentCountError. CachePoolPass::getNamespace($seed,
        // $id), the first holder of the name, threw for every erased
        // `$bundle->getNamespace()`.
        $pdefs = $this->sigs->paramDefaults[$key] ?? [];
        for ($i = $argc; $i < $n; $i++) {
            if (($pdefs[$i] ?? null) === null && !($vmask[$i] ?? false)) { return false; }
        }
        if ($n >= $argc) { return true; }
        if (!$viaVariadic) { return false; }
        foreach ($vmask as $v) {
            if ($v) { return true; }
        }
        return false;
    }


    /** Whether `$holder` DECLARES `$method` static (unknown metadata answers false). */
    private function holderIsStaticMethod(string $holder, string $method): bool
    {
        $cd = $this->classes[$holder] ?? null;
        if ($cd === null) { return false; }
        $mm = $cd->methodMeta[$method] ?? null;
        return $mm !== null && $mm->isStatic;
    }

    /**
     * @return array<string, string> class => the class whose body the method resolves to
     */
    private function methodHolders(string $method): array
    {
        $this->ensureMethodIndex();
        return $this->methodHoldersIdx[$method] ?? [];
    }

    /**
     * method => [class => the class whose body it resolves to], for every class
     * and every method it declares or inherits — one walk up each class's
     * parent chain, built when the class table changes (a closure class added).
     *
     * It replaces a per-METHOD build that walked every class for each method
     * asked about (methods × classes resolveMethodClass calls, the top emitter
     * cost in a php-cs-fixer profile once stacks unwound) and the bounded pair
     * memo in front of resolveMethodClass, whose cross product of misses was the
     * memory problem that bound existed for: this index holds hits only, about
     * classes × methods-per-class entries.
     */
    private function ensureMethodIndex(): void
    {
        $n = \count($this->classes);
        if ($n === $this->methodHoldersClassCount) { return; }
        /** @var array<string, array<string, string>> $idx */
        $idx = [];
        foreach ($this->classes as $cd) {
            /** @var array<string, bool> $seen */
            $seen = [];
            $c = $cd->name;
            while ($c !== '') {
                $pc = $this->classes[$c] ?? null;
                if ($pc === null) { break; }
                foreach ($pc->methodNames as $m => $_) {
                    if (isset($seen[$m])) { continue; }
                    $seen[$m] = true;
                    $idx[(string)$m][$cd->name] = $c;
                }
                $c = $pc->parent;
            }
        }
        $this->methodHoldersIdx = $idx;
        $this->methodHoldersClassCount = $n;
    }
    /**
     * The Generator iterator protocol as method calls on a frame ptr:
     * current()/key()/getReturn() read a frame slot; next()/rewind() drive
     * one resume; valid() primes a fresh generator then tests `state != -1`;
     * send($v) stores the inbound value and resumes, returning the new
     * current. Frame: [resume_fn@0, state@8, current@16, key@24, nextkey@32,
     * sent@40, retval@48].
     */
    /**
     * `current()` / `send()` / `throw()` hand out the frame's `current`@16,
     * which the frame owns and drops at the next yield
     * ({@see EmitLlvmGenerator::emitYield}). A method call's result is the
     * caller's +1 ({@see InsertMemoryOps::isOwnedObj}), so take one — read at
     * the type the caller was handed; an erased one is still the tagged cell.
     */
    private function genCurrentRetain(Type $t, string $reg): string
    {
        $k = $t->kind;
        $fl = ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN) ? 'cell'
            : ($this->isClosureValueType($t) ? 'closure' : $this->discardReleaseFlavor($t));
        if ($fl === '') { return ''; }
        $sv = $this->lastValue;
        $out = $this->rcRetainReg($reg, $fl);
        $this->lastValue = $sv;
        $this->lastValueType = 'i64';
        return $out;
    }

    private function emitGeneratorMethod(\Compile\Mir\MethodCall_ $mc): string
    {
        $out = $this->emitNode($mc->object);
        $out .= $this->coerceToPtr();
        $g = $this->lastValue;
        $m = $mc->method;
        // current/key/valid/rewind all observe the FIRST element, so they
        // prime a fresh generator (advance to the first yield) — PHP rewinds
        // implicitly on first access. next/send drive an already-primed one.
        // `current`@16 holds a tagged cell ({@see EmitLlvmGenerator::emitYield});
        // every reader unboxes to its own declared type. InferCalls types
        // current()/send()/throw() as the generator's element, so `$mc->type` IS
        // that channel — and for a cell/erased one the unbox is a no-op, which
        // leaves the self-describing cell the runtime classifiers want.
        if ($m === 'current') {
            $out .= $this->genPrimeIfFresh($g);
            $out .= $this->genLiveFieldLoad($g, 16);
            $out .= $this->unboxCellToType($mc->type);
            $out .= $this->coerceToI64();
            $out .= $this->genCurrentRetain($mc->type, $this->lastValue);
            $out = $this->finishI64($out, $this->lastValue);
            if ($mc->type->kind === Type::KIND_CELL) {
                $this->markCellOpaque($this->lastValue);
            }
            return $out;
        }
        // `key`@24 is the frame's own cell, exactly as `current` is — and a
        // method call's result is the caller's +1, so take one here too. Handed
        // out bare, the caller's owner (IteratorIterator caching
        // `$this->__key = $inner->key()`) released the frame's key: the
        // generator's next step freed it again and symfony Finder's appended
        // file came back with a dead pathname for a key.
        if ($m === 'key') {
            $out .= $this->genPrimeIfFresh($g);
            $out .= $this->genLiveFieldLoad($g, 24);
            $out .= $this->coerceToI64();
            $out .= $this->genCurrentRetain(Type::cell(), $this->lastValue);
            return $this->finishI64($out, $this->lastValue);
        }
        // `retval`@48 is the frame's own cell, like `current`.
        if ($m === 'getReturn') {
            $out .= $this->genFieldLoad($g, 48);
            $out .= $this->unboxCellToType($mc->type);
            $out .= $this->coerceToI64();
            $out .= $this->genCurrentRetain($mc->type, $this->lastValue);
            $out = $this->finishI64($out, $this->lastValue);
            if ($mc->type->kind === Type::KIND_CELL) {
                $this->markCellOpaque($this->lastValue);
            }
            return $out;
        }
        if ($m === 'rewind') { $out .= $this->genPrimeIfFresh($g); return $this->finishI64($out, '0'); }
        // next()/send() on a generator nobody started run it to its first
        // yield first, as php's ensureInitialized does: next() then steps past
        // that yield, send() makes the value that yield's result.
        if ($m === 'next')   { $out .= $this->genPrimeIfFresh($g); $out .= $this->genResumeCall($g); return $this->finishI64($out, '0'); }
        if ($m === 'send') {
            $out .= $this->genPrimeIfFresh($g);
            $sentPtr = $this->ssa->allocReg();
            $out .= '  ' . $sentPtr . ' = getelementptr inbounds i8, ptr ' . $g . ", i64 40\n";
            if (\count($mc->args) >= 1) {
                // The yield expression is cell-typed — box the sent value so
                // `$x = yield` reads a valid cell (var_dump/echo correct).
                // The frame owns the slot until the yield moves it out; a
                // generator that never reads it drops it when it is destroyed.
                $out .= $this->emitNode($mc->args[0]);
                $out .= $this->genBoxOwned($mc->args[0], true);
                $nsv = $this->lastValue;
                $osv = $this->ssa->allocReg();
                $out .= '  ' . $osv . ' = load i64, ptr ' . $sentPtr . "\n";
                $out .= '  store i64 ' . $nsv . ', ptr ' . $sentPtr . "\n";
                $out .= $this->rcReleaseReg($osv, 'cell');
            }
            $out .= $this->genResumeCall($g);
            $out .= $this->genFieldLoad($g, 16);
            $out .= $this->unboxCellToType($mc->type);
            $out .= $this->coerceToI64();
            $out .= $this->genCurrentRetain($mc->type, $this->lastValue);
            $out = $this->finishI64($out, $this->lastValue);
            if ($mc->type->kind === Type::KIND_CELL) {
                $this->markCellOpaque($this->lastValue);
            }
            return $out;
        }
        if ($m === 'throw') {
            // Inject `$e` at the suspended yield: prime a fresh generator (so
            // it is parked at a yield), stash the exception in the pending-throw
            // global, then resume — the yield resume-point check raises it.
            // Returns the next yielded value (or propagates if uncaught).
            $out .= $this->genPrimeIfFresh($g);
            if (\count($mc->args) >= 1) {
                $out .= $this->emitNode($mc->args[0]);
                $out .= $this->coerceToPtr();
                // The injection becomes `@__mir_thrown`, which owns what it
                // holds ({@see emitThrow}): a borrowed argument is retained.
                if ($this->own->classifyTemp($mc->args[0], $this->lastCallWasBuiltin) <= 0) {
                    $tp = $this->lastValue;
                    $ti = $this->ssa->allocReg();
                    $out .= '  ' . $ti . ' = ptrtoint ptr ' . $tp . " to i64\n";
                    $out .= $this->rcRetainReg($ti, 'obj');
                    $this->lastValue = $tp;
                }
                $out .= '  store ptr ' . $this->lastValue . ", ptr @__mir_gen_throw\n";
            }
            $out .= $this->genResumeCall($g);
            $out .= $this->genFieldLoad($g, 16);
            $out .= $this->unboxCellToType($mc->type);
            $out .= $this->coerceToI64();
            $out .= $this->genCurrentRetain($mc->type, $this->lastValue);
            $out = $this->finishI64($out, $this->lastValue);
            if ($mc->type->kind === Type::KIND_CELL) {
                $this->markCellOpaque($this->lastValue);
            }
            return $out;
        }
        if ($m === 'valid') {
            $out .= $this->genPrimeIfFresh($g);
            $statePtr = $this->ssa->allocReg();
            $out .= '  ' . $statePtr . ' = getelementptr inbounds i8, ptr ' . $g . ", i64 8\n";
            $st2 = $this->ssa->allocReg();
            $out .= '  ' . $st2 . ' = load i64, ptr ' . $statePtr . "\n";
            $ne = $this->ssa->allocReg();
            $out .= '  ' . $ne . ' = icmp ne i64 ' . $st2 . ", -1\n";
            $z = $this->ssa->allocReg();
            $out .= '  ' . $z . ' = zext i1 ' . $ne . " to i64\n";
            return $this->finishI64($out, $z);
        }
        throw new \RuntimeException('EmitLlvm: unsupported Generator method ' . $m);
    }

    /** The built-in Generator frame protocol; other method names must use the
     * ordinary object dispatcher (interfaces may be inferred as Generator-like). */
    private function isGeneratorProtocolMethod(string $m): bool
    {
        return $m === 'current' || $m === 'key' || $m === 'getReturn'
            || $m === 'rewind' || $m === 'next' || $m === 'send'
            || $m === 'throw' || $m === 'valid';
    }

    private bool $inGenArmEmit = false;

    /**
     * An iterator-protocol call on a receiver that may hold a GENERATOR FRAME
     * where the static type cannot say so — an `Iterator`/`Traversable` slot
     * (SPL's IteratorIterator keeps `getIterator()`'s generator in one) or an
     * erased value. A frame is no class instance, so interface dispatch found no
     * arm and the loop saw nothing (symfony Finder's LazyIterator, wrapped in an
     * IteratorIterator, iterated zero files). Probe the word and, for a frame,
     * re-issue the call against the same receiver typed `Generator`. Only a pure
     * receiver (a local, a property) qualifies: it is read once per arm.
     * '' when the call does not qualify.
     */
    private function emitIteratorCallMaybeGenerator(\Compile\Mir\MethodCall_ $mc): string
    {
        if ($this->inGenArmEmit) { return ''; }
        $m = $mc->method;
        if ($m !== 'rewind' && $m !== 'valid' && $m !== 'current' && $m !== 'key' && $m !== 'next') { return ''; }
        $obj = $mc->object;
        $spilled = $obj->kind === Node::KIND_STORE_LOCAL;
        $pure = $obj->kind === Node::KIND_LOAD_LOCAL || $obj->kind === Node::KIND_PROPERTY_ACCESS || $spilled;
        $ok = $obj->type->kind;
        $ocls = \strtolower(\ltrim($ok === Type::KIND_OBJ ? ($obj->type->class ?? '') : '', '\\'));
        $may = $ok === Type::KIND_CELL || $ok === Type::KIND_UNKNOWN
            || ($ok === Type::KIND_OBJ && ($ocls === 'iterator' || $ocls === 'traversable'));
        if (!$may) { return ''; }
        $this->inGenArmEmit = true;
        $out = '';
        $spilledStore = $obj;
        if ($spilled) {
            // A receiver a hidden local co-owns ({@see SpillFreshBases}): store
            // it ONCE, then every arm reads the local — a pure receiver again.
            $out .= $this->emitNode($obj);
            $obj = new \Compile\Mir\LoadLocal($this->asStoreLocalNode($obj)->name, $obj->type);
            $mc->object = $obj;
        }
        $tmpName = '';
        if (!$pure) {
            // An impure receiver (a call result) is evaluated ONCE into a
            // hidden slot; every arm then reads the slot.
            $tmpName = '@itg.recv.' . (string)$this->iterCounter;
            $this->iterCounter = $this->iterCounter + 1;
            $tmpSlot = $this->ssa->allocReg();
            $this->locals->slots[$tmpName] = $tmpSlot;
            $out .= $this->emitNode($obj);
            $out .= $this->coerceToI64();
            $out .= '  ' . $tmpSlot . " = alloca i64\n";
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $tmpSlot . "\n";
            $spilledStore = $obj;
            $obj = new \Compile\Mir\LoadLocal($tmpName, $obj->type);
            $mc->object = $obj;
        }
        $out .= $this->emitNode($obj);
        $out .= $this->coerceToI64();
        $out .= $this->untagCarrierIr($this->lastValue);
        $out .= $this->genFrameProbeIr($this->lastValue);
        $isGen = $this->genFrameReg;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $res . "\n";
        $genL = $this->ssa->allocLabel('itg.gen');
        $normL = $this->ssa->allocLabel('itg.obj');
        $endL = $this->ssa->allocLabel('itg.end');
        $void = $mc->type->kind === Type::KIND_VOID;
        $out .= '  br i1 ' . $isGen . ', label %' . $genL . ', label %' . $normL . "\n";
        $out .= $genL . ":\n";
        $g = \Compile\Mir\NodeClone::node($obj);
        $g->type = Type::obj('Generator');
        $out .= $this->emitGeneratorMethod(new \Compile\Mir\MethodCall_($g, $m, $mc->args, $mc->type));
        if (!$void) {
            $out .= $this->coerceToI64();
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        }
        $out .= '  br label %' . $endL . "\n";
        $out .= $normL . ":\n";
        $out .= $this->emitMethodCallInner($mc);
        if (!$void) {
            $out .= $this->coerceToI64();
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        }
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $this->inGenArmEmit = false;
        if ($spilled || $tmpName !== '') { $mc->object = $spilledStore; }
        if ($tmpName !== '') { unset($this->locals->slots[$tmpName]); }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** Resume a generator once iff it is not yet started (state == 0). */
    private function genPrimeIfFresh(string $g): string
    {
        $statePtr = $this->ssa->allocReg();
        $out = '  ' . $statePtr . ' = getelementptr inbounds i8, ptr ' . $g . ", i64 8\n";
        $st = $this->ssa->allocReg();
        $out .= '  ' . $st . ' = load i64, ptr ' . $statePtr . "\n";
        $fresh = $this->ssa->allocReg();
        $out .= '  ' . $fresh . ' = icmp eq i64 ' . $st . ", 0\n";
        $doL = $this->ssa->allocLabel('gm.prime');
        $skL = $this->ssa->allocLabel('gm.primed');
        $out .= '  br i1 ' . $fresh . ', label %' . $doL . ', label %' . $skL . "\n";
        $out .= $doL . ":\n" . $this->genResumeCall($g) . '  br label %' . $skL . "\n";
        $out .= $skL . ":\n";
        return $out;
    }

    /**
     * `current`@16 / `key`@24 as a reader sees them: null once the generator is
     * finished. One that returned nulled both itself; one an exception ended
     * still holds its last value, which only the frame's destruction drops.
     */
    private function genLiveFieldLoad(string $g, int $off): string
    {
        $this->rt->needsTagged = true;
        $out = $this->genFieldLoad($g, 8);
        $fin = $this->ssa->allocReg();
        $out .= '  ' . $fin . ' = icmp eq i64 ' . $this->lastValue . ", -1\n";
        $out .= $this->genFieldLoad($g, $off);
        $bn = $this->ssa->allocReg();
        $out .= '  ' . $bn . " = call i64 @__manticore_box_null()\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = select i1 ' . $fin . ', i64 ' . $bn . ', i64 ' . $this->lastValue . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** Emit `load (frame + off)` into a fresh reg; sets $this->lastValue. */
    private function genFieldLoad(string $g, int $off): string
    {
        $p = $this->ssa->allocReg();
        $out = '  ' . $p . ' = getelementptr inbounds i8, ptr ' . $g . ', i64 ' . (string)$off . "\n";
        $v = $this->ssa->allocReg();
        $out .= '  ' . $v . ' = load i64, ptr ' . $p . "\n";
        $this->lastValue = $v;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * A class_id-switch arm's body reduced to a form that ignores which SSA
     * registers it happened to be given — two arms with the same canonical form
     * compute the same thing and can share one block.
     *
     * A property dispatch emits one arm per CLASS, but the arm is a function of
     * the SLOT (offset, width, signedness, declared type, array-hint), not of the
     * class: every class inheriting a property at the same offset emits a
     * byte-identical block down to the register numbering. On an erased receiver
     * with a deep hierarchy that is the bulk of the site.
     *
     * Only registers DEFINED inside the arm are renamed — an outer register
     * (the receiver pointer, the result slot, the merge label) keeps its name and
     * must therefore match exactly for two arms to be judged equal. That is what
     * makes this sound rather than a heuristic: identical remaining text plus a
     * consistent renaming of purely local names is the same straight-line block.
     */
    private function canonArm(string $body): string
    {
        // Pass 1: the names this block defines, in definition order.
        /** @var array<string, string> */
        $ren = [];
        $n = 0;
        $lines = \explode("\n", $body);
        foreach ($lines as $l) {
            $t = \ltrim($l);
            if ($t === '' || $t[0] !== '%') { continue; }
            $eq = \strpos($t, ' = ');
            if ($eq === false) { continue; }
            $name = \substr($t, 0, $eq);
            if (isset($ren[$name])) { continue; }
            $ren[$name] = '%#' . (string)$n;
            $n = $n + 1;
        }
        if ($ren === []) { return $body; }
        // Pass 2: rewrite every occurrence of those names. Hand-rolled rather
        // than a regex: `%r1` must not match inside `%r12`, and this runs per
        // dispatch arm on every polymorphic site in the module. Build chunks,
        // not one character at a time: the old `$out = $out . $c` made a large
        // arm quadratic in both copying and allocator virtual reservations.
        /** @var string[] $chunks */
        $chunks = [];
        $len = \strlen($body);
        $i = 0;
        while ($i < $len) {
            $pct = \strpos($body, '%', $i);
            if ($pct === false) {
                $chunks[] = \substr($body, $i);
                break;
            }
            if ($pct > $i) { $chunks[] = \substr($body, $i, $pct - $i); }
            $j = $pct + 1;
            while ($j < $len) {
                $d = $body[$j];
                if (($d >= 'a' && $d <= 'z') || ($d >= 'A' && $d <= 'Z')
                    || ($d >= '0' && $d <= '9') || $d === '_' || $d === '.') {
                    $j = $j + 1;
                    continue;
                }
                break;
            }
            $tok = \substr($body, $pct, $j - $pct);
            $chunks[] = $ren[$tok] ?? $tok;
            $i = $j;
        }
        return \implode('', $chunks);
    }

    /** Whether `$cls` (or an ancestor) implements `$iface`. */
    private function classImplementsIface(string $cls, string $iface): bool
    {
        $key = $cls . '|' . $iface;
        if (isset($this->classImplementsIfaceCache[$key])) {
            return $this->classImplementsIfaceCache[$key];
        }
        $seen = [];
        $stack = [$cls];
        while ($stack !== []) {
            $c = \ltrim((string)\array_pop($stack), '\\');
            if ($c === '' || isset($seen[$c])) { continue; }
            $seen[$c] = true;
            if ($c === $iface) {
                $this->classImplementsIfaceCache[$key] = true;
                return true;
            }
            if (!isset($this->classes[$c])) { continue; }
            $cd = $this->classes[$c];
            foreach ($cd->interfaces as $i) { $stack[] = $i; }
            if ($cd->parent !== '') { $stack[] = $cd->parent; }
        }
        $this->classImplementsIfaceCache[$key] = false;
        return false;
    }

    /**
     * php's `Error: Call to a member function m() on null` for a typed object
     * receiver that holds null. Only a receiver that is a plain local (never
     * `$this`) is guarded: it is read again by the call itself, so nothing is
     * evaluated twice. One compare and a cold branch.
     */
    private function nullReceiverGuard(\Compile\Mir\MethodCall_ $n): string
    {
        $o = $n->object;
        if ($o->kind !== Node::KIND_LOAD_LOCAL || $o->name === 'this' || $o->type->kind !== Type::KIND_OBJ
            || isset($this->enums[$o->type->class ?? ''])) { return ''; }
        // An enum case rides as its ordinal, and 0 is a valid one: skip any type an enum can inhabit.
        foreach ($this->enums as $en => $_e) {
            if ($this->classImplements((string)$en, $o->type->class ?? '')) { return ''; }
        }
        $out = $this->emitNode($o);
        $out .= $this->coerceToI64();
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = icmp eq i64 ' . $this->lastValue . ", 0\n";
        return $out . $this->emitThrowIf($z, 'Error', 'Call to a member function ' . $n->method . '() on null');
    }

    /** Line of the method call being emitted, for the calls it is rewritten into. */
    private int $methodSiteLine = 0;

    /**
     * A method call is often emitted as other method calls built on the spot (the
     * `__call` / plain split, a dynamic arm, an ArrayAccess desugar) that carry no
     * line: the frame they push stood at line 0 — Twig's `->render()` through a
     * receiver some class answers by `__call`, and ux-live-component could not find
     * its template line (symfony-demo `/blog/search`, a 500). They take the line of
     * the call they stand for.
     */
    private function emitMethodCall(\Compile\Mir\MethodCall_ $n): string
    {
        if ($n->line === 0) { $n->line = $this->methodSiteLine; }
        $prev = $this->methodSiteLine;
        $this->methodSiteLine = $n->line;
        $out = $this->emitMethodCallAt($n);
        $this->methodSiteLine = $prev;
        return $out;
    }

    private function emitMethodCallAt(\Compile\Mir\MethodCall_ $n): string
    {
        if ($this->isPtrReceiver($n->object)) {
            $pm = $this->emitPtrMember($n);
            if ($pm !== null) { return $pm; }
        }
        $acls = $n->object->type->kind === Type::KIND_OBJ ? ($n->object->type->class ?? '') : '';
        $aerr = $acls !== '' ? $this->methodAccessError($acls, $n->method) : '';
        if ($aerr !== '') {
            if ($this->resolveMethodClass($acls, '__call') !== '') {
                $elems = [];
                foreach ($n->args as $a) { $elems[] = new \Compile\Mir\ArrayElement_(null, $a); }
                $argsArr = new \Compile\Mir\ArrayLit($elems, Type::vec(Type::cell()));
                $nameNode = new \Compile\Mir\StringConst($n->method, Type::string_());
                return $this->emitMethodCall(new \Compile\Mir\MethodCall_($n->object, '__call', [$nameNode, $argsArr], $n->type));
            }
            return $this->emitAccessDenied($n->object, $aerr) . $this->emitMethodCallChecked($n);
        }
        return $this->emitMethodCallChecked($n);
    }

    private function emitMethodCallChecked(\Compile\Mir\MethodCall_ $n): string
    {
        $guard = $this->nullReceiverGuard($n);
        if ($guard !== '') { return $guard . $this->emitMethodCallUnguarded($n); }
        return $this->emitMethodCallUnguarded($n);
    }

    private function emitMethodCallUnguarded(\Compile\Mir\MethodCall_ $n): string
    {
        // A static method reached through an object (`$o->m()`, `$this->m(...)` closure body):
        // there is no receiver parameter, so passing it shifted every argument. Evaluate the
        // receiver for its side effects and call the static symbol.
        $statCls = $this->staticClassOf($n->object);
        if ($statCls !== '' && isset($this->classes[$statCls])) {
            $smm = $this->classes[$statCls]->methodMeta[$n->method] ?? null;
            if ($smm !== null && $smm->isStatic) {
                $sdecl = $smm->declaringClass !== '' ? $smm->declaringClass : $statCls;
                return $this->emitNode($n->object)
                    . $this->emitNode(new \Compile\Mir\StaticCall_($sdecl, $n->method, $n->args, $n->type, $statCls));
            }
        }
        $sp = $this->emitErasedSpreadMethodCall($n);
        if ($sp !== null) { return $sp; }
        $hm = $this->emitHmapCall($n);
        if ($hm !== null) { return $hm; }
        $depDiag = $this->deprecatedMethodDiag($this->staticClassOf($n->object), $n->method, $n->line);
        if ($depDiag !== '') { return $depDiag . $this->emitMethodCallInner($n); }
        return $this->emitMethodCallInner($n);
    }

    /**
     * `$erased->m(...$pack)` where many classes declare `m`: the per-class
     * virtual dispatch and the per-arm unpack of the pack are the shared
     * {@see dynamicMethodSpreadArmHelper} (symfony's `->m(...\func_get_args())`
     * proxies spliced ~260 KB of IR each). Null = keep the inline path.
     */
    private function emitErasedSpreadMethodCall(\Compile\Mir\MethodCall_ $n): ?string
    {
        if ($this->noSpreadRoute || \count($n->args) !== 1 || $n->args[0]->kind !== Node::KIND_SPREAD) { return null; }
        $rk = $n->object->type->kind;
        if ($rk !== Type::KIND_CELL && $rk !== Type::KIND_UNKNOWN) { return null; }
        $op = $this->asSpreadNode($n->args[0])->operand;
        $pt = $op->type;
        $erasedPack = $pt->kind === Type::KIND_UNKNOWN;
        // A typed pack keys its own helper and is unpacked there as its type says:
        // Monomorphize clones a forwarding method per pack shape (`assoc[string, cell]`,
        // `vec[int]`), and each clone inlined one arm per class declaring the method
        // (ContainerBuilder::createService's `$proxy->__construct(...$arguments)`: 14 MB).
        if (!$erasedPack && !$pt->isArray()) { return null; }
        if ($op->kind !== Node::KIND_LOAD_LOCAL && $op->kind !== Node::KIND_STORE_LOCAL) { return null; }
        // No by-ref veto: the site's only argument is the spread, and a pack element reaches a
        // parameter by VALUE on the inline path as well ({@see emitSpreadFill}), so a by-ref
        // parameter on some class changes nothing the helper could carry differently. Vetoing the
        // NAME let one by-ref constructor anywhere in the program keep every `->__construct(...$a)`
        // inline: PDOStatement::makeObject spliced ~5 000 arms and a 419 KiB -O0 frame.
        if (\count($this->methodHolders($n->method)) < 8) { return null; }
        $sym = $this->dynamicMethodSpreadArmHelper($n->object->type, -1, $n->method, Type::cell(), $n->srcArgc,
            $erasedPack ? null : $pt);
        if ($sym === '') { return null; }
        $out = $this->emitNode($n->object);
        $out .= $this->coerceToI64();
        $recv = $this->lastValue;
        $out .= $this->emitNode($op);
        if ($erasedPack) {
            $out .= $this->cellToPtr();
        } else {
            $out .= $this->coerceToPtr();
        }
        $argsP = $this->lastValue;
        $r = $this->ssa->allocReg();
        $site = $this->siteTraceArgs($n->line, $out);
        $out .= '  ' . $r . ' = call i64 ' . $sym . '(i64 ' . $recv . ', ptr ' . $argsP . ', ' . $site . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        $this->markCellOpaque($r);
        if ($n->type->kind !== Type::KIND_CELL && $n->type->kind !== Type::KIND_UNKNOWN
            && $n->type->kind !== Type::KIND_VOID) {
            $out .= $this->unboxCellToType($n->type);
        }
        return $out;
    }
    /**
     * `$r->m(...)` on an ERASED receiver when no class declares `m` but some
     * class has `__call`. The receiver is not necessarily one of those classes:
     * a Closure answers `__invoke` / `call`, anything else is php's Error. So
     * the receiver is spilled once and the arm is picked at run time instead
     * of dispatching blindly into an unrelated class's `__call`.
     */
    /** @var array<int, Node> MethodCall_ nodes already wrapped by {@see emitMixedMagicCall}, kept
     *  alive so their id names no later node: a freed node's id is handed out again, and the
     *  next call reusing it skipped its own magic check, depending on emission order. */
    private array $mixedMagicDone = [];

    /** @var array<string, bool> */
    private array $magicOnlyCache = [];

    /**
     * Does some class answer `$method` ONLY through `__call` — it neither
     * declares nor inherits the method but defines `__call`?
     */
    private function magicOnlyClassExists(string $method): bool
    {
        if (isset($this->magicOnlyCache[$method])) { return $this->magicOnlyCache[$method]; }
        $found = false;
        foreach ($this->classes as $cd) {
            if ($cd->isStruct || isset($this->enums[$cd->name]) || $this->isClosureClass($cd->name)) { continue; }
            if ($this->resolveMethodClass($cd->name, $method) === ''
                && $this->resolveMethodClass($cd->name, '__call') !== '') { $found = true; break; }
        }
        $this->magicOnlyCache[$method] = $found;
        return $found;
    }

    /**
     * Does a class below `$class` answer `$method` ONLY through `__call`? `Carbon::setTimestamp()` is typed `DateTime`, whose subclass is the
     * one that serves `->setMicroseconds()` via `__call`.
     */
    private function descendantAnswers(string $class, string $method): bool
    {
        foreach ($this->selfAndDescendants($class) as $d) {
            if ($this->resolveMethodClass($d, $method) === '' && $this->resolveMethodClass($d, '__call') !== '') { return true; }
        }
        return false;
    }

    /**
     * A call on an ERASED receiver where some classes declare `$method` and
     * others only define `__call`: `tap($thing)->add()` is a
     * `HigherOrderTapProxy`, which has no `add()`. The declared-method dispatch
     * has no arm for such a class, so the proxy ran `Thing::add` on its own
     * slots. Decide at run time: an object whose class lacks the method and
     * has `__call` goes through `__call` (as the all-magic reroute does); every
     * other receiver takes the ordinary dispatch.
     */
    /**
     * `call i64 (i64 cell)`-shaped verdict for {@see emitMixedMagicCall}: 1 when the value is an object
     * whose class has `__call` and lacks `$method`, else 0. One module routine for every name — the
     * per-class answer is the MAGIC_ONLY table, built once from the method_exists index — fronted by
     * a per-site verdict cache, so a site that keeps seeing one class pays one compare. A name no
     * class answers only through `__call` is a constant 0; one that up to four do keeps a small pure
     * per-name test ({@see magicOnlySmallHelper}).
     * Returns the IR of the call; the result is in lastValue.
     */
    private function magicOnlyVerdict(string $cellV, string $method): string
    {
        $lm = \strtolower($method);
        $ids = $this->magicOnlyClassIds($lm);
        if ($ids === []) {
            $this->lastValue = '0';
            $this->lastValueType = 'i64';
            return '';
        }
        $r = $this->ssa->allocReg();
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        if (\count($ids) <= 4) {
            return '  ' . $r . ' = call i64 ' . $this->magicOnlySmallHelper($lm, $ids) . '(i64 ' . $cellV . ")\n";
        }
        $sym = $this->magicOnlyHelper();
        $ic = $this->icSlot('{ i64, i64, ptr, i64 }', '{ i64 0, i64 0, ptr ' . $this->litStr($lm)
            . ', i64 ' . (string)$this->fnvHash64($lm) . ' }');
        return '  ' . $r . ' = call i64 ' . $sym . '(i64 ' . $cellV . ', ptr ' . $ic . ")\n";
    }

    /**
     * A fresh inline cache for the call site being emitted: a mutable global of `$type`, starting
     * as `$init` (its cache words zero, any constant key the site carries filled in).
     *
     * Named by the enclosing function's symbol and the site's ordinal in it — a function of the
     * body text alone, so a prelude body emits the same name in every program and a coalesced
     * `linkonce_odr` body shares one slot. `weak`: never dropped from a split part that holds it
     * but not its user, and two objects defining one name (a prelude body in the app and in the
     * stdlib) fold to one.
     */
    private function icSlot(string $type, string $init): string
    {
        $base = $this->cellSinkFnOverride ?? $this->frame->name;
        $n = $this->icOrdinals[$base] ?? 0;
        $this->icOrdinals[$base] = $n + 1;
        $sym = '@__mc_ic.' . \str_replace('-', 'n', (string)$this->fnvHash64($base)) . '.' . (string)$n;
        $this->dispatchDataIr .= $sym . ' = weak hidden global ' . $type . ' ' . $init . ", align 8\n";
        return $sym;
    }

    /**
     * `i64 @<sym>(i64 cell, ptr ic)` and the MAGIC_ONLY table it reads,
     * built on first use.
     */
    private function magicOnlyHelper(): string
    {
        if ($this->magicOnlySym !== '') { return $this->magicOnlySym; }
        $sym = '@' . $this->mirHelperSym('__mir_magic_only');
        $this->magicOnlySym = $sym;
        $this->rt->needsTagged = true;
        $this->rt->needsStrcmp = true;
        $this->ensureMethodClassIds();
        /** @var array<int, bool> $callIds */
        $callIds = [];
        foreach ($this->methodClassIds['__call'] ?? [] as $id) { $callIds[(int)$id] = true; }
        /** @var array<int, array<string, int>> $byClass class id => lower-cased name => its hash */
        $byClass = [];
        foreach ($this->methodClassIds ?? [] as $lname => $ids) {
            foreach ($ids as $id) {
                if (!isset($callIds[(int)$id])) { continue; }
                $byClass[(int)$id][(string)$lname] = $this->fnvHash64((string)$lname);
            }
        }
        \ksort($byClass, SORT_NUMERIC);
        $rowsSym = '@' . $this->mirHelperSym('__mc_magic_only_rows');
        $rows = [];
        foreach ($byClass as $cid => $names) {
            \asort($names, SORT_NUMERIC);
            $cells = [];
            foreach ($names as $nm => $h) { $cells[] = '{ i64, ptr } { i64 ' . (string)$h . ', ptr ' . $this->litStr((string)$nm) . ' }'; }
            $nsym = $rowsSym . '.' . (string)$cid;
            $this->dispatchDataIr .= $nsym . ' = weak_odr hidden unnamed_addr constant [' . (string)\count($cells)
                . ' x { i64, ptr }] [' . \implode(', ', $cells) . "]\n";
            $rows[] = '{ i64, i64, ptr } { i64 ' . (string)$cid . ', i64 ' . (string)\count($cells) . ', ptr ' . $nsym . ' }';
        }
        $n = \count($rows);
        $this->dispatchDataIr .= $rowsSym . ' = weak_odr hidden unnamed_addr constant [' . (string)$n
            . ' x { i64, i64, ptr }] [' . \implode(', ', $rows) . "]\n";
        $this->dispatchDataIr .= \Compile\Mir\RuntimeLibrary::magicOnlyFindFn();
        $vbit = (string)\Compile\MemoryAbi::IC_VERDICT_BIT;
        $keep = '-' . (string)((int)$vbit + 1);
        $tail = "  %w = load i64, ptr %ic\n"
            . '  %wd = and i64 %w, ' . $keep . "\n"
            . "  %hit = icmp eq i64 %wd, %desc\n"
            . "  br i1 %hit, label %cached, label %probe1\n"
            . "cached:\n"
            . '  %wv = and i64 %w, ' . $vbit . "\n"
            . "  ret i64 %wv\n"
            . "probe1:\n"
            . "  %ic1 = getelementptr inbounds i64, ptr %ic, i64 1\n"
            . "  %w1 = load i64, ptr %ic1\n"
            . '  %wd1 = and i64 %w1, ' . $keep . "\n"
            . "  %hit1 = icmp eq i64 %wd1, %desc\n"
            . "  br i1 %hit1, label %cached1, label %miss\n"
            . "cached1:\n"
            . '  %wv1 = and i64 %w1, ' . $vbit . "\n"
            . "  ret i64 %wv1\n"
            . "miss:\n"
            . "  %dp = inttoptr i64 %desc to ptr\n"
            . '  %cidp = getelementptr inbounds i8, ptr %dp, i64 ' . (string)\Compile\MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET . "\n"
            . "  %cid = load i64, ptr %cidp\n"
            . '  %res = tail call i64 @__mc_magic_only_find(i64 %cid, ptr ' . $rowsSym . ', i64 ' . (string)$n . ", ptr %ic, i64 %desc)\n"
            . "  ret i64 %res\n";
        $this->dynamicMethodHelpers['__mir_magic_only'] = $this->magicOnlyBody($sym, ', ptr %ic', $tail);
        return $sym;
    }

    /**
     * A magic-only verdict function: `i64 @<sym>(i64 cell<params>)`. Classifies the cell — an object
     * cell or a raw object pointer — by arithmetic on the word alone, so an inlined copy stays
     * loop-invariant; only a REF cell loads, and its target is classified once more. Then loads the
     * object's descriptor into `%desc` and runs `$objTail`, which must `ret`. Anything that is not an
     * object answers 0.
     */
    private function magicOnlyBody(string $sym, string $params, string $objTail): string
    {
        $this->rt->needsTagged = true;
        $cls = function (string $v, string $s, string $refTarget): string {
            $out = '  %isbox' . $s . ' = icmp ugt i64 ' . $v . ", -4503599627370496\n"
                . '  br i1 %isbox' . $s . ', label %box' . $s . ', label %raw' . $s . "\n"
                . 'box' . $s . ":\n"
                . '  %sh' . $s . ' = lshr i64 ' . $v . ", 48\n"
                . '  %nib' . $s . ' = and i64 %sh' . $s . ", 15\n"
                . '  %isobj' . $s . ' = icmp eq i64 %nib' . $s . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_OBJ . "\n"
                . '  %pay' . $s . ' = and i64 ' . $v . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n"
                . '  br i1 %isobj' . $s . ', label %obj, label %' . ($refTarget === '' ? 'no' : 'notobj' . $s) . "\n";
            if ($refTarget !== '') {
                $out .= 'notobj' . $s . ":\n"
                    . '  %isref' . $s . ' = icmp eq i64 %nib' . $s . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_REF . "\n"
                    . '  br i1 %isref' . $s . ', label %' . $refTarget . ", label %no\n";
            }
            return $out . 'raw' . $s . ":\n"
                . '  %lo' . $s . ' = icmp ugt i64 ' . $v . ", 65535\n"
                . '  %hi' . $s . ' = icmp ult i64 ' . $v . ", 281474976710656\n"
                . '  %pl' . $s . ' = and i1 %lo' . $s . ', %hi' . $s . "\n"
                . '  br i1 %pl' . $s . ', label %rawchk' . $s . ", label %no\n"
                . 'rawchk' . $s . ":\n"
                . '  %rp' . $s . ' = inttoptr i64 ' . $v . " to ptr\n"
                . '  %tp' . $s . ' = getelementptr inbounds i8, ptr %rp' . $s . ", i64 -8\n"
                . '  %tw' . $s . ' = load i64, ptr %tp' . $s . "\n"
                . '  %isro' . $s . ' = icmp eq i64 %tw' . $s . ', ' . (string)\Compile\MemoryAbi::RC_TAG_MAGIC . "\n"
                . '  %isre' . $s . ' = icmp eq i64 %tw' . $s . ', ' . (string)\Compile\MemoryAbi::ENUM_TAG_MAGIC . "\n"
                . '  %israw' . $s . ' = or i1 %isro' . $s . ', %isre' . $s . "\n"
                . '  br i1 %israw' . $s . ", label %obj, label %no\n";
        };
        return 'define hidden i64 ' . $sym . '(i64 %v' . $params . ") {\nentry:\n"
            . $cls('%v', '', 'ref')
            . "ref:\n"
            . "  %tgtp = inttoptr i64 %pay to ptr\n"
            . "  %tgt = load i64, ptr %tgtp\n"
            . $cls('%tgt', '.r', '')
            . "obj:\n"
            . "  %p = phi i64 [ %pay, %box ], [ %v, %rawchk ], [ %pay.r, %box.r ], [ %tgt, %rawchk.r ]\n"
            . "  %pp = inttoptr i64 %p to ptr\n"
            . '  %dpp = getelementptr inbounds i8, ptr %pp, i64 ' . (string)\Compile\MemoryAbi::OBJECT_DESCRIPTOR_OFFSET . "\n"
            . "  %desc = load i64, ptr %dpp\n"
            . $objTail
            . "no:\n"
            . "  ret i64 0\n}\n\n";
    }

    /**
     * The classes that answer `$lm` only through `__call`: they have `__call` and lack the method.
     * @return int[]
     */
    private function magicOnlyClassIds(string $lm): array
    {
        $this->ensureMethodClassIds();
        /** @var array<int, bool> $has */
        $has = [];
        foreach ($this->methodClassIds[$lm] ?? [] as $id) { $has[(int)$id] = true; }
        $out = [];
        foreach ($this->methodClassIds['__call'] ?? [] as $id) {
            if (!isset($has[(int)$id])) { $out[] = (int)$id; }
        }
        return $out;
    }

    /**
     * For a name only a few classes answer through `__call`: a pure per-name test of the class id
     * against that set. For up to four classes this costs less code than a call
     * plus a cache global, and it stays loop-invariant, so the optimizer can hoist it — a cache it
     * writes could not be.
     * @param int[] $ids
     */
    private function magicOnlySmallHelper(string $lm, array $ids): string
    {
        $key = '__mir_magic_only_s|' . $lm;
        $sym = '@' . $this->mirHelperSym($this->keyedHelperName('__mir_magic_only_s_', $lm));
        if (isset($this->dynamicMethodHelpers[$key])) { return $sym; }
        $tail = "  %dp = inttoptr i64 %desc to ptr\n"
            . '  %cidp = getelementptr inbounds i8, ptr %dp, i64 ' . (string)\Compile\MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET . "\n"
            . "  %cid = load i64, ptr %cidp\n";
        $acc = 'false';
        foreach ($ids as $i => $id) {
            $tail .= '  %e' . (string)$i . ' = icmp eq i64 %cid, ' . (string)$id . "\n";
            $tail .= '  %o' . (string)$i . ' = or i1 ' . $acc . ', %e' . (string)$i . "\n";
            $acc = '%o' . (string)$i;
        }
        $tail .= '  %z = zext i1 ' . $acc . " to i64\n  ret i64 %z\n";
        $this->dynamicMethodHelpers[$key] = $this->magicOnlyBody($sym, '', $tail);
        return $sym;
    }

    /** Can {@see magicCallHelper} take this call's arguments: no spread, and each a value whose box takes no reference. */
    private function magicCallShareable(\Compile\Mir\MethodCall_ $mc): bool
    {
        foreach ($mc->args as $a) {
            if ($a->kind === Node::KIND_SPREAD) { return false; }
            $k = $a->type->kind;
            if ($k !== Type::KIND_CELL && $k !== Type::KIND_UNKNOWN && $k !== Type::KIND_INT && $k !== Type::KIND_BOOL
                && $k !== Type::KIND_FLOAT && $k !== Type::KIND_NULL && $k !== Type::KIND_STRING
                && $k !== Type::KIND_OBJ) { return false; }
        }
        return true;
    }

    /**
     * `i64 (i64 recv, i64 name, i64 a0..a(n-1), i64 btline, ptr btfile)`: `$recv->__call($name, [$a0, …])`
     * for {@see emitMixedMagicCall}, one body per arity. Spliced into each site, the erased `__call`
     * dispatch and its argument checks were ~60 IR lines a call.
     */
    private function magicCallHelper(int $argc): string
    {
        $key = '__mir_callmagic|' . (string)$argc;
        $sym = '@' . $this->mirHelperSym('__mir_callmagic_' . (string)$argc);
        if (isset($this->dynamicMethodHelpers[$key])) { return $sym; }
        $this->dynamicMethodHelpers[$key] = '';
        $oldSsa = $this->ssa;
        $oldLocals = $this->locals;
        $oldCf = $this->cf;
        $oldArena = $this->arena;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldCellProv = $this->cellProv;
        $oldCellSinkOrd = $this->cellSinkOrd;
        $oldCellSinkFn = $this->cellSinkFnOverride;
        $oldNeedsBacktrace = $this->rt->needsBacktrace;
        $oldBtLine = $this->btLineOverride;
        $oldBtFile = $this->btFileOverride;
        $oldBtSsa = $this->btLineOverrideSsa;
        // Everything a method call leaves behind for its own site, as dynamicMethodSpreadArmHelper
        // keeps it: the dispatch below would otherwise hand its argc, pads and result to the next
        // site of the frame that asked for this helper.
        $oldClassId = $this->classIdReg;
        $oldRawRef = $this->rawRefCall;
        $oldSpread = $this->spreadTail;
        $oldPad = $this->lastPadArgs;
        $oldVdResult = $this->vdResult;
        $oldVdArm = $this->vdArmList;
        $oldVdArgc = $this->vdSiteArgc;
        $this->ssa = new SsaBuilder();
        $this->ssa->reset();
        $this->resetCellGuardFrame();
        $this->cellSinkFnOverride = \ltrim($sym, '@');
        $this->locals = new \Compile\Mir\LocalSlots();
        $this->cf = new \Compile\Mir\ControlFlow();
        $this->arena = new \Compile\Mir\ArenaContext();
        $this->rawRefCall = false;
        $this->spreadTail = null;
        $this->lastPadArgs = '';
        $this->vdResult = '';
        $this->vdArmList = '';
        $this->vdSiteArgc = 0;
        $this->useSiteTraceParams();
        $cell = Type::cell();
        $params = 'i64 %o, i64 %n';
        $body = '';
        foreach (['o' => '%o', 'n' => '%n'] as $nm => $p) {
            $s = $this->ssa->allocReg();
            $body .= '  ' . $s . " = alloca i64\n  store i64 " . $p . ', ptr ' . $s . "\n";
            $this->locals->slots['__mc_cm_' . $nm] = $s;
        }
        $elems = [];
        for ($i = 0; $i < $argc; $i = $i + 1) {
            $params .= ', i64 %a' . (string)$i;
            $s = $this->ssa->allocReg();
            $body .= '  ' . $s . " = alloca i64\n  store i64 %a" . (string)$i . ', ptr ' . $s . "\n";
            $this->locals->slots['__mc_cm_a' . (string)$i] = $s;
            $elems[] = new \Compile\Mir\ArrayElement_(null, new \Compile\Mir\LoadLocal('__mc_cm_a' . (string)$i, $cell));
        }
        $call = new \Compile\Mir\MethodCall_(new \Compile\Mir\LoadLocal('__mc_cm_o', $cell), '__call',
            [new \Compile\Mir\LoadLocal('__mc_cm_n', $cell), new \Compile\Mir\ArrayLit($elems, Type::vec($cell))], $cell);
        $body .= $this->emitNode($call);
        $body .= $this->coerceToI64();
        $text = 'define hidden i64 ' . $sym . '(' . $params . ", i64 %btline, ptr %btfile) {\nentry:\n" . $body
            . '  ret i64 ' . $this->lastValue . "\n}\n\n";
        $this->dynamicMethodHelpers[$key] = $text;
        $this->ssa = $oldSsa;
        $this->locals = $oldLocals;
        $this->cf = $oldCf;
        $this->arena = $oldArena;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;
        $this->rt->needsBacktrace = $oldNeedsBacktrace;
        $this->btLineOverride = $oldBtLine;
        $this->btFileOverride = $oldBtFile;
        $this->btLineOverrideSsa = $oldBtSsa;
        $this->classIdReg = $oldClassId;
        $this->rawRefCall = $oldRawRef;
        $this->spreadTail = $oldSpread;
        $this->lastPadArgs = $oldPad;
        $this->vdResult = $oldVdResult;
        $this->vdArmList = $oldVdArm;
        $this->vdSiteArgc = $oldVdArgc;
        return $sym;
    }

    private function emitMixedMagicCall(\Compile\Mir\MethodCall_ $mc, bool $boxObject = false): string
    {
        $out = $this->emitNode($mc->object);
        $recvOwned = $this->freshRcArgFlavor($mc->object) !== '';
        // A typed receiver is a raw object pointer: the guard and the dispatch below speak cells.
        if ($boxObject) { $out .= $this->boxToCell($mc->object->type); }
        $out .= $this->coerceToI64();
        $cellV = $this->lastValue;
        $tag = \substr($this->ssa->allocReg(), 2);
        $cellName = '__emx' . $tag;
        $cellSlot = $this->ssa->allocReg();
        $out .= '  ' . $cellSlot . " = alloca i64\n";
        $out .= '  store i64 ' . $cellV . ', ptr ' . $cellSlot . "\n";
        $this->locals->slots[$cellName] = $cellSlot;
        $cell = Type::cell();
        $str = fn (string $s): Node => new \Compile\Mir\StringConst($s, Type::string_());
        $t = fn (): Node => new \Compile\Mir\LoadLocal($cellName, $cell);
        // is_object && method_exists(__call) && !method_exists(method): one module routine over the
        // MAGIC_ONLY table behind a per-site verdict cache, not a body per method name.
        $out .= $this->magicOnlyVerdict($cellV, $mc->method);
        $pr = $this->lastValue;
        $predName = '__emxp' . $tag;
        $predSlot = $this->ssa->allocReg();
        $out .= '  ' . $predSlot . " = alloca i64\n  store i64 " . $pr . ', ptr ' . $predSlot . "\n";
        $this->locals->slots[$predName] = $predSlot;
        $magicOnly = new \Compile\Mir\LoadLocal($predName, Type::int_());
        if (!$this->magicCallShareable($mc)) {
            $elems = [];
            foreach ($mc->args as $a) { $elems[] = new \Compile\Mir\ArrayElement_(null, $a); }
            $argsArr = new \Compile\Mir\ArrayLit($elems, Type::vec($cell));
            $viaMagic = new \Compile\Mir\MethodCall_($t(), '__call', [$str($mc->method), $argsArr], $cell);
            $plain = $mc->rebuilt($t(), $mc->args, $mc->type);
            $this->mixedMagicDone[\spl_object_id($plain)] = $plain;
            $out .= $this->emitNode(new \Compile\Mir\Ternary($magicOnly, $viaMagic, $plain, $cell));
        } else {
            // The `__call` arm is one shared helper per arity ({@see magicCallHelper}); an argument
            // that runs code is evaluated once, before the choice, as only one arm runs anyway.
            /** @var array<string, string> $owned */
            $owned = [];
            $args = [];
            foreach ($mc->args as $a) {
                $args[] = $this->invokeArgRunsCode($a) ? $this->dynHoistOperand($a, $out, $owned, true) : $a;
            }
            $plain = $mc->rebuilt($t(), $args, $mc->type);
            $this->mixedMagicDone[\spl_object_id($plain)] = $plain;
            $res = $this->ssa->allocReg();
            $out .= '  ' . $res . " = alloca i64\n";
            $isM = $this->ssa->allocReg();
            $out .= '  ' . $isM . ' = icmp ne i64 ' . $pr . ", 0\n";
            $magL = $this->ssa->allocLabel('mmc.magic');
            $plainL = $this->ssa->allocLabel('mmc.plain');
            $endL = $this->ssa->allocLabel('mmc.end');
            $out .= '  br i1 ' . $isM . ', label %' . $magL . ', label %' . $plainL . "\n" . $magL . ":\n";
            $regs = '';
            foreach ($args as $a) {
                $out .= $this->emitNode($a);
                $out .= $this->boxToCell($a->type);
                $regs .= ', i64 ' . $this->lastValue;
            }
            $nameCell = $this->ssa->allocReg();
            $out .= '  ' . $nameCell . ' = call i64 @__manticore_box_ptr(ptr '
                . $this->strLitId($this->pool->intern($mc->method)) . ")\n";
            $site = $this->siteTraceArgs($mc->line, $out);
            $mr = $this->ssa->allocReg();
            $out .= '  ' . $mr . ' = call i64 ' . $this->magicCallHelper(\count($args)) . '(i64 ' . $cellV
                . ', i64 ' . $nameCell . $regs . ', ' . $site . ")\n";
            $out .= '  store i64 ' . $mr . ', ptr ' . $res . "\n  br label %" . $endL . "\n" . $plainL . ":\n";
            $out .= $this->emitNode($plain);
            $out .= $this->boxToCell($plain->type);
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n  br label %" . $endL . "\n" . $endL . ":\n";
            $lr = $this->ssa->allocReg();
            $out .= '  ' . $lr . ' = load i64, ptr ' . $res . "\n";
            $this->lastValue = $lr;
            $this->lastValueType = 'i64';
            $this->markCellOpaque($lr);
            $out .= $this->releaseHoistedArgs($owned);
        }
        // Both arms read the receiver through a local, a borrow: the fresh temp is this site's to give back.
        // `collect($x)->map(…)` takes this path wherever some class has `__call` and no `map`.
        if ($recvOwned) { $out .= $this->rcReleaseReg($cellV, 'cell'); }
        if ($mc->type->kind !== Type::KIND_CELL && $mc->type->kind !== Type::KIND_UNKNOWN
            && $mc->type->kind !== Type::KIND_VOID) {
            $out .= $this->unboxCellToType($mc->type);
        }
        return $out;
    }
    private function emitErasedMagicCall(\Compile\Mir\MethodCall_ $mc): string
    {
        $out = $this->emitNode($mc->object);
        $recvOwned = $this->freshRcArgFlavor($mc->object) !== '';
        $out .= $this->coerceToI64();
        $cellV = $this->lastValue;
        $rawV = $this->ssa->allocReg();
        $out .= '  ' . $rawV . ' = and i64 ' . $cellV . ", 281474976710655\n";
        $tag = \substr($this->ssa->allocReg(), 2);
        $cellName = '__emc' . $tag;
        $fnName = '__emf' . $tag;
        $cellSlot = $this->ssa->allocReg();
        $fnSlot = $this->ssa->allocReg();
        $out .= '  ' . $cellSlot . " = alloca i64\n";
        $out .= '  store i64 ' . $cellV . ', ptr ' . $cellSlot . "\n";
        $out .= '  ' . $fnSlot . " = alloca i64\n";
        $out .= '  store i64 ' . $rawV . ', ptr ' . $fnSlot . "\n";
        $this->locals->slots[$cellName] = $cellSlot;
        $this->locals->slots[$fnName] = $fnSlot;
        $cell = Type::cell();
        $str = fn (string $s): Node => new \Compile\Mir\StringConst($s, Type::string_());
        $t = fn (): Node => new \Compile\Mir\LoadLocal($cellName, $cell);
        $fnT = fn (): Node => new \Compile\Mir\LoadLocal($fnName, Type::closure());
        $call = fn (string $f, array $args, Type $ty): Node => new \Compile\Mir\Call($f, $args, $ty);
        $err = fn (Node $msg): Node => new \Compile\Mir\Call('__mir_throw_error', [$msg], $cell);
        $lm = \strtolower($mc->method);
        if ($lm === '__invoke') {
            $onClosure = new \Compile\Mir\Invoke_($fnT(), $mc->args, $cell);
            $onClosure->srcArgc = -2;
        } elseif ($lm === 'call' && $mc->args !== []) {
            // rebind then invoke: the typed `call` arm answers a raw word, not a cell
            $bound = new \Compile\Mir\MethodCall_($fnT(), 'bindTo', [$mc->args[0]], Type::closure());
            $onClosure = new \Compile\Mir\Invoke_($bound, \array_slice($mc->args, 1), $cell);
        } else {
            $onClosure = $err($str('Call to undefined method Closure::' . $mc->method . '()'));
        }
        $elems = [];
        foreach ($mc->args as $a) { $elems[] = new \Compile\Mir\ArrayElement_(null, $a); }
        $argsArr = new \Compile\Mir\ArrayLit($elems, Type::vec($cell));
        $magic = $this->anyClassDeclares('__call');
        $isObj = $call('is_object', [$t()], Type::bool_());
        $rest = $call('__mir_member_call_error', [$t(), $str($mc->method)], $cell);
        if ($magic) {
            $viaMagic = new \Compile\Mir\MethodCall_($t(), '__call', [$str($mc->method), $argsArr], $cell);
            $hasMagic = new \Compile\Mir\Ternary($isObj, $call('method_exists', [$t(), $str('__call')], Type::bool_()),
                new \Compile\Mir\BoolConst(false, Type::bool_()), Type::bool_());
            $rest = new \Compile\Mir\Ternary($hasMagic, $viaMagic, $rest, $cell);
        }
        $tree = new \Compile\Mir\Ternary(new \Compile\Mir\Instanceof_($t(), 'Closure'), $onClosure,
            $rest, $cell);
        $out .= $this->emitNode($tree);
        if ($recvOwned) { $out .= $this->rcReleaseReg($cellV, 'cell'); }
        if ($mc->type->kind !== Type::KIND_CELL && $mc->type->kind !== Type::KIND_UNKNOWN
            && $mc->type->kind !== Type::KIND_VOID) {
            $out .= $this->unboxCellToType($mc->type);
        }
        return $out;
    }

    /**
     * A call site whose candidate callee reads `func_get_args()` re-emits the
     * arguments past its arity into the overflow channel ({@see faPush}) AFTER
     * the call's own argument evaluation, so an impure argument ran twice —
     * `find($view = $this->normalizeName($view))` normalised the name again
     * from the already-assigned value. Evaluate the receiver and the impure
     * arguments ONCE up front; both emissions then reuse the registers.
     */
    private function emitMethodCallInner(\Compile\Mir\MethodCall_ $n): string
    {
        $mc = $n;
        if ($mc->srcArgc >= 0 && $mc->args !== [] && $this->callSiteMayOverflowArgs($mc)) {
            $mark = \count($this->preEvalNodes);
            $pre = '';
            $nodes = [$mc->object];
            foreach ($mc->args as $a) { $nodes[] = $a; }
            $impure = false;
            foreach ($mc->args as $a) { if (!$this->indirectOperandIsPure($a)) { $impure = true; } }
            if ($impure) {
                $release = '';
                foreach ($nodes as $nd) {
                    if ($this->indirectOperandIsPure($nd)) { continue; }
                    $litMark = \count($this->litElemDropRegs);
                    $pre .= $this->emitNode($nd);
                    $pre .= $this->preEvalTempOwner($nd, $litMark);
                    $release = $this->preEvalRelease . $release;
                    $this->preEvalNodes[] = $nd;
                    $this->preEvalRegs[] = $this->lastValue;
                    $this->preEvalTypes[] = $this->lastValueType;
                }
                $body = $this->emitMethodCallInnerBody($mc);
                $rv = $this->lastValue;
                $rt = $this->lastValueType;
                $this->popPreEval($mark);
                $this->lastValue = $rv;
                $this->lastValueType = $rt;
                return $pre . $body . $release;
            }
        }
        return $this->emitMethodCallInnerBody($mc);
    }

    private string $preEvalRelease = '';

    /**
     * A pre-evaluated node reads as BORROWED to every release predicate, so the
     * site that pre-evaluates a fresh temp owns its +1. Asked BEFORE the node is
     * registered, while the predicates still answer for it: left in
     * {@see $preEvalRelease} for after the call. Unreleased, `(new
     * Collection($p))->contains(fn …)` stranded the receiver, the closure and
     * everything the closure captured, once per call.
     */
    private function preEvalTempOwner(Node $nd, int $litMark): string
    {
        $this->preEvalRelease = '';
        if ($this->isFreshStringTemp($nd)) {
            $out = $this->coerceToPtr();
            $this->preEvalRelease = $this->freeStrTemp($nd, $this->lastValue);
            return $out;
        }
        $flavor = $this->freshRcArgFlavor($nd);
        $out = '';
        $regs = [];
        $flavs = [];
        $owned = false;
        if ($flavor !== '') {
            $out = $this->coerceToI64();
            $owned = \str_starts_with($this->lastValue, '%');
            if ($owned) {
                $regs[] = $this->lastValue;
                $flavs[] = $flavor;
            }
        }
        $this->takeLitElemDrops($litMark, $owned, $regs, $flavs, $owned ? $this->lastValue : '');
        $i = 0;
        foreach ($regs as $r) {
            $this->preEvalRelease .= $this->rcReleaseReg($r, $flavs[$i]);
            $i = $i + 1;
        }
        return $out;
    }

    /** Does some class that may answer `$mc` read `func_get_args()` with fewer parameters than the call passes? */
    private function callSiteMayOverflowArgs(\Compile\Mir\MethodCall_ $mc): bool
    {
        $argc = \count($mc->args);
        foreach ($this->methodHolders($mc->method) as $decl) {
            $sym = $decl . '__' . $mc->method;
            if (!($this->sigs->usesFuncArgs[$sym] ?? false)) { continue; }
            if (\count($this->sigs->paramTypes[$sym] ?? []) - 1 < $argc) { return true; }
        }
        return false;
    }

    private function emitMethodCallInnerBody(\Compile\Mir\MethodCall_ $n): string
    {
        $mc = $n;
        // Routed to one body with no dispatch (a reified receiver whose argument
        // does not fit the binding's claim runs the origin's erased method): a
        // plain call with the receiver as `$this`, so the callee's own erased
        // params drive the arg coercions. A call built here at emit time
        // (`$x[...]` → `offsetGet`, `$o(...)` → `__invoke`) never met
        // ResolveOverloads, so the same rule decides it now; its node type is
        // still the spec's, so an erased (cell) result is decoded to it.
        // The erased thunk has just checked its claims itself: its own call to the
        // spec method must not route back through it.
        $route = $mc->direct !== '' ? $mc->direct
            : (\str_ends_with($this->frame->name, '$erased') ? ''
                : ResolveOverloads::claimRoute($mc, $this->claimedFns, $this->classes));
        if ($route !== '') {
            $dArgs = [$mc->object];
            foreach ($mc->args as $a) { $dArgs[] = $a; }
            $rt = $mc->direct !== '' ? $n->type : ($this->sigs->returnType[$route] ?? $n->type);
            $dc = new \Compile\Mir\Call($route, $dArgs, $rt);
            $dc->srcArgc = $mc->srcArgc;
            $dc->recvArgs = 1;
            $out = $this->emitNode($dc);
            if ($rt->kind === Type::KIND_CELL && $n->type->kind !== Type::KIND_CELL
                && $n->type->kind !== Type::KIND_VOID) {
                $out .= $this->unboxCellToType($n->type);
            }
            return $out;
        }
        // A method on a `#[TypeDef]` receiver: a direct call with the scalar as
        // the first argument. Nothing to dispatch on — the class is final and has
        // no runtime identity. Routed through the ordinary Call path so the
        // callee's declared param types drive the arg coercions.
        $td = $mc->object->type->typeDefClass();
        if ($td !== null && isset($this->typeDefs[$td])) {
            $tdArgs = [$mc->object];
            foreach ($mc->args as $a) { $tdArgs[] = $a; }
            return $this->emitNode(
                new \Compile\Mir\Call($td . '__' . $mc->method, $tdArgs, $n->type),
            );
        }
        if ($this->isGeneratorType($mc->object->type)
            && $this->isGeneratorProtocolMethod($mc->method)) {
            return $this->emitGeneratorMethod($mc);
        }
        $genArm = $this->emitIteratorCallMaybeGenerator($mc);
        if ($genArm !== '') { return $genArm; }
        // Closure methods. `$fn->bindTo($obj, $scope?)` rebinds `$this`;
        // `$fn->call($obj, ...args)` rebinds then invokes in one step. Gated on
        // a closure receiver so a user class's own `call`/`bindTo` is untouched.
        $recvType = $mc->object->type;
        // Only object types carry a class name. Reading class metadata from an
        // erased receiver can be null; keep it out of the string-prefix helper.
        $recvCls = $recvType->kind === Type::KIND_OBJ ? $recvType->class : '';
        $isClosureRecv = $recvType->kind === Type::KIND_CLOSURE
            || ($recvCls !== '' && $this->isClosureClass($recvCls));
        // An ERASED receiver (a closure read back out of a static-prop array
        // element, `self::$h['k'] ??= static fn…`) answers `bindTo` too: no class
        // declares the name, and routing it through `__call` dispatched a closure
        // into an unrelated class's `__call`.
        $erasedRecv = ($recvType->kind === Type::KIND_CELL || $recvType->kind === Type::KIND_UNKNOWN)
            && !$this->anyClassDeclares($mc->method);
        if ($isClosureRecv && !$this->inErasedInvokeArm &&\strtolower($mc->method) === '__invoke') {
            // srcArgc -2: a known closure, skip the erased-callee object arm (it would rebuild this call)
            $iv = new \Compile\Mir\Invoke_($mc->object, $mc->args, $n->type);
            $iv->srcArgc = -2;
            return $this->emitNode($iv);
        }
        // An erased receiver may be a Closure OR an invokable object. Virtual
        // dispatch on the name alone ran the first class's `__invoke` on a closure env.
        if (!$this->inErasedInvokeArm && \strtolower($mc->method) === '__invoke' && $this->anyClassHasMethod('__invoke')
            && ($recvType->kind === Type::KIND_CELL || $recvType->kind === Type::KIND_UNKNOWN)) {
            return $this->emitErasedExplicitInvoke($n, $mc);
        }
        if (($isClosureRecv || $erasedRecv) && $mc->method === 'bindTo'&& \count($mc->args) >= 1) {
            $out = $this->emitClosureRebind($mc->object, $mc->args[0]);
            if ($erasedRecv && ($n->type->kind === Type::KIND_CELL || $n->type->kind === Type::KIND_UNKNOWN)) {
                $out .= $this->boxToCell(Type::closure());
            }
            return $out;
        }
        if ($isClosureRecv && $mc->method === 'call' && \count($mc->args) >= 1) {
            $out = $this->emitClosureRebind($mc->object, $mc->args[0]);
            $bound = $this->lastValue;
            $argList = 'ptr ' . $bound;
            $argTypes = 'ptr';
            $k = \count($mc->args);
            // ⚠ `->call()` does NOT bind by reference, and neither do we. Its
            // own signature is `call(?object $newThis, mixed ...$args)`, so the
            // arguments are already by-value copies by the time they are
            // forwarded — php warns "Argument #N must be passed by reference,
            // value given" and passes the value. Teaching this site the dynamic
            // by-ref mask would bind where the oracle does not. Verified
            // against php 8.5 in tests/aot/cases/closure_byref_rebind.php.
            $fpi = $this->ssa->allocReg();
            $out .= '  ' . $fpi . ' = load i64, ptr ' . $bound . "\n";
            $callGate = $this->closureRefGate($k - 1);
            $callMask = '';
            if ($callGate !== 0) {
                $out .= $this->closureRefMaskChain($fpi);
                $callMask = $this->lastValue;
            }
            for ($ai = 1; $ai < $k; $ai = $ai + 1) {
                $a = $mc->args[$ai];
                $slot = $ai - 1;
                if ($callMask !== '' && ($callGate & (1 << $slot)) !== 0) {
                    // Still BY VALUE — only the callee's unconditional deref is
                    // accommodated. See emitDynByRefValueArg.
                    $out .= $this->emitDynByRefValueArg($a, $callMask, $slot);
                } else {
                    $out .= $this->emitNode($a);
                    if ($this->isCellBoxableArg($a->type)) { $out .= $this->boxToCell($a->type); }
                    else { $out .= $this->coerceToI64(); }
                }
                $argList .= ', i64 ' . $this->lastValue;
                $argTypes .= ', i64';
            }
            $fp = $this->ssa->allocReg();
            $out .= '  ' . $fp . ' = inttoptr i64 ' . $fpi . " to ptr\n";
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call i64 (' . $argTypes . ') ' . $fp . '(' . $argList . ")\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
            if ($this->isCellScalarParam($n->type)) { $out .= $this->unboxCellToType($n->type); }
            if ($n->type->kind === Type::KIND_CELL) {
                $this->markCellOpaque($this->lastValue);
            }
            return $out;
        }
        // Method overloading: an unresolved instance method on a class that
        // defines __call reroutes to `$obj->__call('name', [args])` — rebuilt as
        // a real MethodCall so the normal arg-boxing / dispatch path applies.
        $mcStatic = $mc->object->type->class ?? '';
        if ($mcStatic !== '' && isset($this->classes[$mcStatic])
            && $this->resolveMethodClass($mcStatic, $mc->method) === ''
            && $this->resolveMethodClass($mcStatic, '__call') !== '') {
            $elems = [];
            foreach ($mc->args as $a) { $elems[] = new \Compile\Mir\ArrayElement_(null, $a); }
            $argsArr = new \Compile\Mir\ArrayLit($elems, Type::vec(Type::cell()));
            $nameNode = new \Compile\Mir\StringConst($mc->method, Type::string_());
            $call = new \Compile\Mir\MethodCall_($mc->object, '__call', [$nameNode, $argsArr], $mc->type);
            return $this->emitMethodCall($call);
        }
        // Same reroute with the receiver's class ERASED. Only when NO class in
        // the table declares the method: then every possible runtime receiver
        // answers through __call, and the rewritten call's own virtual dispatch
        // picks the right declarer. (`__call` is a real method, so that dispatch
        // never lands back here — no recursion.)
        //
        // The MIXED case — some classes declare the method, others only __call —
        // is NOT handled: the two shapes need different argument lists, so they
        // cannot share one switch, and the arg emission below is already built
        // against the resolved callee's signature. Recorded in docs/ROADMAP.md.
        if ($mcStatic !== '' && isset($this->classes[$mcStatic]) && $mc->object->type->kind === Type::KIND_OBJ
            && ($this->mixedMagicDone[\spl_object_id($mc)] ?? null) !== $mc
            && $this->resolveMethodClass($mcStatic, $mc->method) === ''
            && $this->resolveMethodClass($mcStatic, '__call') === ''
            && $this->descendantAnswers($mcStatic, $mc->method)) {
            return $this->emitMixedMagicCall($mc, true);
        }
        if (!isset($this->classes[$mcStatic]) && ($this->mixedMagicDone[\spl_object_id($mc)] ?? null) !== $mc
            && ($mc->object->type->kind === Type::KIND_CELL || $mc->object->type->kind === Type::KIND_UNKNOWN)
            && $this->anyClassDeclares($mc->method) && $this->magicOnlyClassExists($mc->method)) {
            return $this->emitMixedMagicCall($mc);
        }
        if (!isset($this->classes[$mcStatic]) && !$this->anyClassDeclares($mc->method)) {
            if ($mc->object->type->kind === Type::KIND_CELL || $mc->object->type->kind === Type::KIND_UNKNOWN) {
                return $this->emitErasedMagicCall($mc);
            }
        }
        if (!isset($this->classes[$mcStatic]) && !$this->anyClassDeclares($mc->method)
            && $this->anyClassDeclares('__call')) {
            $elems = [];
            foreach ($mc->args as $a) { $elems[] = new \Compile\Mir\ArrayElement_(null, $a); }
            $argsArr = new \Compile\Mir\ArrayLit($elems, Type::vec(Type::cell()));
            $nameNode = new \Compile\Mir\StringConst($mc->method, Type::string_());
            $call = new \Compile\Mir\MethodCall_($mc->object, '__call', [$nameNode, $argsArr], $mc->type);
            return $this->emitMethodCall($call);
        }
        $out = $this->emitNode($mc->object);
        // Asked now: {@see $lastCallWasBuiltin} describes the node just emitted, and the receiver guard
        // below emits a builtin of its own. Asked after the call, `collect($x)->map(…)` read as a builtin
        // result, a borrow, and every intermediate Collection of a chain stayed alive.
        $recvFlavor = \Compile\Debug::$rcRecvTemp ? $this->freshRcArgFlavor($mc->object) : '';
        $out .= $this->coerceToI64();
        $thisArg = $this->lastValue;
        $recvWord = $thisArg;
        // A cell receiver that holds a tagged scalar (a `false|Box` result) is php's Error, not a wild dereference.
        if ($mc->object->type->kind === Type::KIND_CELL) {
            $out .= $this->emitRecvGuard($mc->method, $thisArg);
        }
        // A `mixed`/cell receiver carries a NaN-boxed object — strip the tag to
        // the raw object pointer so both the `$this` arg and the class_id
        // virtual dispatch read the object, not the boxed bits (else SIGSEGV).
        // UNKNOWN counts: an untyped property (`public $defn;`) is stored boxed
        // but reads back as unknown, and the class_id load then dereferenced the
        // OBJECT tag itself. Masking a raw pointer is a no-op — every userspace
        // address fits in the 48 payload bits, which is why the `$this` slot is
        // masked unconditionally too.
        if ($mc->object->type->kind === Type::KIND_CELL
            || $mc->object->type->kind === Type::KIND_UNKNOWN) {
            $unb = $this->ssa->allocReg();
            $out .= '  ' . $unb . ' = and i64 ' . $thisArg . ", 281474976710655\n";
            $thisArg = $unb;
        }
        $argList = 'i64 ' . $thisArg;
        $argTemps = [];
        /** @var string[] tagged cell arg temps to drop after the call */
        $cellArgTemps = [];
        /** @var string[] fresh rc arg temps, with the flavor each is released by */
        $rcArgRegs = [];
        $rcArgFlavs = [];
        /** @var array<int,array{0:Node,1:string}> boxed cell args to drop after the call */
        $cellBoxDrops = [];
        $cellBoxSlots = [];
        $reboxSlots = [];
        $reboxTmps = [];
        $cellBoxTmps = [];
        $refSlotDrops = '';
        $static = $mc->object->type->class ?? '';
        $fallback = $this->resolveMethodClass($static, $mc->method);
        if ($fallback === '') { $fallback = $static; }
        if ($static !== '' && !isset($this->classes[$static])) {
            foreach ($this->methodHolders($mc->method) as $cn => $r) {
                if ($this->classImplementsIface($cn, $static)) { $fallback = $r; break; }
            }
            if ($fallback === $static) {
                foreach ($this->methodHolders($mc->method) as $r) { $fallback = $r; break; }
            }
        } elseif ($static !== '' && !isset($this->sigs->paramTypes[$fallback . '__' . $mc->method])) {
            // An ABSTRACT declaration resolves the name but has no body, so it
            // has no signature either: the by-ref mask came back empty and
            // `$b->step($v)` through an abstract `step(int &$x)` passed the
            // VALUE 3 where every override dereferences an address. A
            // descendant's override answers, as an interface's implementors do.
            foreach ($this->methodHolders($mc->method) as $cn => $r) {
                if ($cn !== $static && isset($this->sigs->paramTypes[$r . '__' . $mc->method])
                    && $this->classImplementsIface($cn, $static)) { $fallback = $r; break; }
            }
        }
        // A fully ERASED receiver (`public $defn;` with no declared type) leaves
        // $static empty, so neither branch above ran and the parameter tables
        // below were looked up under an empty key: the site coerced its args
        // against an EMPTY signature and handed a `string|int` CELL param a RAW
        // int. symfony's ArgvInput reaches InputDefinition::hasArgument that way
        // and the -1 of `hasArgument($c - 1)` was read as a NaN-boxed pointer.
        // The class_id switch below already scans every class for the method,
        // and in the same order — resolve here too, so the ONE coercion the call
        // site emits speaks the ABI the arms were selected for.
        if ($static === '' && $fallback === '') {
            // An INSTANCE holder first: a static one (a trait's `static dispatch(...$args)`)
            // has no `$this` slot, so a site speaking its signature drops the arguments.
            foreach ($this->methodHolders($mc->method) as $r) {
                if ($fallback === '' || $this->holderIsStaticMethod($fallback, $mc->method)) { $fallback = $r; }
                if (!$this->holderIsStaticMethod($fallback, $mc->method)) { break; }
            }
        }
        // An ABSTRACT declaration has no body, so no signature: the site read
        // an empty by-ref mask and handed `abstract function m(&$x)` the VALUE
        // of `$n`, which the implementation then dereferenced. Speak the ABI of
        // an implementation reachable from the receiver's class instead.
        if ($fallback !== '' && $static !== '' && isset($this->classes[$static])
            && !isset($this->sigs->paramTypes[$fallback . '__' . $mc->method])) {
            foreach ($this->methodHolders($mc->method) as $cn => $r) {
                if (isset($this->sigs->paramTypes[$r . '__' . $mc->method])
                    && $this->classImplementsIface((string)$cn, $static)) {
                    $fallback = $r;
                    break;
                }
            }
        }
        // The fallback's signature decides how many arguments the site emits
        // ({@see faCallArgsRecv} trims the surplus), so on a receiver that is no
        // one concrete class it must be a holder that can TAKE them: the first
        // holder of `next` (an Iterator's, no params) made `$brk->next(3)` drop
        // its argument before the class_id switch reached
        // IntlBreakIterator::next(?int), which then read its default.
        if ($fallback !== '' && ($static === '' || !isset($this->classes[$static]))) {
            $argc = \count($mc->args) + 1;
            // A variadic holder "takes" any count, yet trims the site to ITS arity: while another holder takes the
            // arguments by name, that one decides (`addTag(Tag ...$t)` first made `Definition::addTag($n, $attrs)` lose $attrs).
            if (!$this->holderTakesArgs($fallback, $mc->method, $argc, false) || $this->holderIsStaticMethod($fallback, $mc->method)) {
                $direct = false;
                foreach ($this->methodHolders($mc->method) as $cn => $r) {
                    if ($static !== '' && !$this->classImplementsIface($cn, $static)) { continue; }
                    if ($this->holderTakesArgs($r, $mc->method, $argc, false) && !$this->holderIsStaticMethod($r, $mc->method)) { $fallback = $r; $direct = true; break; }
                }
                if (!$direct && (!$this->holderTakesArgs($fallback, $mc->method, $argc) || $this->holderIsStaticMethod($fallback, $mc->method))) {
                    foreach ($this->methodHolders($mc->method) as $cn => $r) {
                        if ($static !== '' && !$this->classImplementsIface($cn, $static)) { continue; }
                        if ($this->holderTakesArgs($r, $mc->method, $argc) && !$this->holderIsStaticMethod($r, $mc->method)) { $fallback = $r; break; }
                    }
                }
            }
        }
        // An ENUM method takes its case ORDINAL as `$this`, not a pointer. A
        // cell receiver (`?Enum` is a cell — an ordinal cannot carry null, see
        // LowerTypes::classHintType) holds box_object(singleton), and the mask
        // above left the SINGLETON POINTER in $thisArg: `$this === Enum::Case`
        // then compared a pointer against an ordinal and answered false for
        // every case. Load the ordinal the singleton records, the same +16 slot
        // unboxCellToType's enum arm reads.
        //
        // Only when the enum is the SOLE declarer of the name: with a non-enum
        // candidate in play the class_id switch below dispatches on $thisArg as
        // an object, and an ordinal has no header to read.
        if ($fallback !== '' && isset($this->enums[$fallback])
            && ($mc->object->type->kind === Type::KIND_CELL
                || $mc->object->type->kind === Type::KIND_UNKNOWN)
            && !$this->nonEnumDeclares($mc->method)) {
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = inttoptr i64 ' . $thisArg . " to ptr\n";
            $g = $this->ssa->allocReg();
            $out .= '  ' . $g . ' = getelementptr i8, ptr ' . $p . ", i64 16\n";
            $ord = $this->ssa->allocReg();
            $out .= '  ' . $ord . ' = load i64, ptr ' . $g . "\n";
            $thisArg = $ord;
            $argList = 'i64 ' . $thisArg;
        }
        // Nothing implements this method — anywhere. Every switch ARM below is
        // already dropped when its candidate cannot resolve the method (see the
        // `$t === ''` skip), but the DEFAULT arm still named a callee on faith,
        // so the module got a symbol nothing defines and clang failed the build.
        // php answers that at RUNTIME, when the call is reached, so this does
        // too — a build must not die over a branch that never runs.
        //
        // symfony/cache reaches it through an OPTIONAL dependency: a
        // `MessageBusInterface` property with symfony/messenger absent leaves
        // the hint pointing at a type no compiled class implements, and asking
        // its result for `->last(...)` put an undefined `Http\Response::last`
        // in the module and failed the whole tier-2 link.
        //
        // Placed HERE, before the arguments are emitted, because php does not
        // evaluate them: `$e->alsoMissing(mark('one'))` raises without ever
        // running `mark`. The RECEIVER is already emitted above, which php also
        // does — it has to, to know the class it is complaining about. Both
        // `__call` reroutes ran far above, so their absence is settled.
        if ($this->methodHasNoImpl($static, $mc->method)) {
            $name = $static !== '' ? $static : 'object';
            $thr = new \Compile\Mir\Call(
                '__mir_throw_error',
                [new \Compile\Mir\StringConst(
                    'Call to undefined method ' . $name . '::' . $mc->method . '()',
                    Type::string_())],
                Type::cell(),
            );
            return $out . $this->emitNode($thr);
        }
        // By-ref mask of the resolved callee. A method's param 0 is the
        // implicit `$this`, so call arg index `ai` maps to param `ai + 1` —
        // forward the slot address rather than the dereferenced value, or a
        // recursive `array &$param` call corrupts (the callee re-derefs it).
        $mask = $this->sigs->refParams[$fallback . '__' . $mc->method] ?? [];
        $ptypes = $this->sigs->paramTypes[$fallback . '__' . $mc->method] ?? [];
        $tmask = $this->sigs->taggedParams[$fallback . '__' . $mc->method] ?? [];
        $ahmask = $this->sigs->arrayHintedParams[$fallback . '__' . $mc->method] ?? [];
        // A STATIC fallback (`[$o, 'm']` / an erased `$o->m()` naming a static method) has no
        // `$this` param: the site still builds receiver-first, so its signature is read one
        // slot to the right, and each arm drops the receiver word ({@see vdArmArgs}).
        $fbStatic = $this->holderIsStaticMethod($fallback, $mc->method);
        if ($fbStatic) {
            /** @var array<int, bool> $m2 */
            $m2 = [];
            foreach ($mask as $i => $v) { $m2[(int)$i + 1] = $v; }
            $mask = $m2;
            /** @var array<int, Type> $p2 */
            $p2 = [];
            foreach ($ptypes as $i => $v) { $p2[(int)$i + 1] = $v; }
            $ptypes = $p2;
            /** @var array<int, bool> $t2 */
            $t2 = [];
            foreach ($tmask as $i => $v) { $t2[(int)$i + 1] = $v; }
            $tmask = $t2;
            /** @var array<int, bool> $a2 */
            $a2 = [];
            foreach ($ahmask as $i => $v) { $a2[(int)$i + 1] = $v; }
            $ahmask = $a2;
        }
        // The repr each argument is ACTUALLY emitted in, indexed like the
        // parameter list (0 is `$this`). A virtual-dispatch arm that disagrees
        // with the fallback's signature has to re-coerce, and it can only do
        // that from what the site really produced — the fallback's DECLARED
        // type is a different thing, and reading `$c - 1` as the `string` the
        // fallback declares is how an int -1 became a pointer. An index left
        // unset (by-ref, spread, pre-boxed array) is skipped by the fixup.
        $argOutTypes = [];
        // Param indices some OTHER candidate takes by reference while the fallback does not:
        // the site passes the address and a by-value arm loads it (see vdArmArgs).
        $widenRef = ($mc->object->type->kind === Type::KIND_UNION || !isset($this->classes[$static]))
            ? $this->siteRefUnion($mc->object->type, $mc->method) : [];
        // A cell argument reads back at every arm's type, so a by-value holder's typed param
        // does not cost a by-ref holder its address (`$bag->initialize($_SESSION[$k])` beside
        // an unrelated `initialize(object $o)`).
        $widenCell = $widenRef === [] && ($mc->object->type->kind === Type::KIND_UNION || !isset($this->classes[$static]))
            ? $this->siteRefUnion($mc->object->type, $mc->method, true) : [];
        $widen = [];
        // The same address when the FALLBACK takes the param by reference: a by-value arm still reads through it.
        $addrLoad = [];
        // Raw caller lvalue → cell by-ref param: scratch slots to write back
        // after the call, parallel with the caller's own types.
        $cellBoxSlots = [];
        $cellBoxTmps = [];
        $cellBoxTypes = [];
        $siteArgs = $this->faCallArgs($fallback . '__' . $mc->method, $mc->args, $fbStatic ? 0 : 1);
        // Lowering could not name the method ({@see MethodCall_::$argsUnbound}): the written
        // arguments past a variadic fallback's fixed params cross one by one, each in its own
        // repr, and every arm packs or binds them against its own signature ({@see vdArmArgsBase}).
        $unboundPack = false;
        if ($mc->argsUnbound) {
            foreach ($this->methodHolders($mc->method) as $decl) {
                if (\in_array(true, $this->sigs->variadicParams[$decl . '__' . $mc->method] ?? [], true)) { $unboundPack = true; break; }
            }
        }
        if ($unboundPack) {
            $siteArgs = $mc->args;
            $fvi = \count($ptypes) - 1;
            if ($fvi >= 1 && ($this->sigs->variadicParams[$fallback . '__' . $mc->method][$fbStatic ? $fvi - 1 : $fvi] ?? false)) {
                $ptypes[$fvi] = Type::cell();
            }
            for ($q = \count($ptypes); $q <= \count($mc->args); $q = $q + 1) { $ptypes[$q] = Type::cell(); }
        }
        if (!$unboundPack && $widenRef === [] && $widenCell === [] && $this->frame->isTrampoline) {
            $boxes = false;
            foreach ($siteArgs as $j => $sa) {
                if ($this->cellArrayParamNeedsBoxing($ptypes[$j + 1] ?? null, $sa->type)) { $boxes = true; }
            }
            if (!$boxes) { $out .= $this->trampBindPrepare($siteArgs, $mask, 1, $ptypes, false, $fallback . '__' . $mc->method); }
        }
        $ai = 0;
        foreach ($siteArgs as $a) {
            // `$obj->m(...$arr)`: expand across the method's declared params
            // (index 0 is `$this`, so call arg `ai` is param `ai+1`).
            if ($a->kind === Node::KIND_SPREAD) {
                // NOT expanded here: the pack's tail is filled from the CALLEE's
                // defaults, and an erased receiver's arms need not share the
                // fallback's signature — `$o->__construct(...['C'])` took some
                // unrelated class's `= 0` for its second param. Each arm (and
                // the single-target path) expands it against its own params.
                $out .= $this->emitSpreadOperand($a->operand);
                $this->spreadTail = [$this->lastValue, $ai + 1, $a->operand->type->element ?? null];
                $ai = \count($ptypes) - 1;
                continue;
            }
            if (!($mask[$ai + 1] ?? false)
                && (($widenRef[$ai + 1] ?? false) || (($widenCell[$ai + 1] ?? false) && $a->type->kind === Type::KIND_CELL))
                && $this->isByRefAddressable($a)) {
                $out .= $this->emitByRefArg($a);
                $argList .= ', i64 ' . $this->lastValue;
                $widen[$ai + 1] = $a->type;
            } elseif ($this->argIsByRef($mask, $ai + 1, $a)
                && $this->isByRefAddressable($a)
                && $this->byRefNeedsCellUnbox($a, $ptypes, $ai + 1)
            ) {
                // A CELL lvalue handed to a raw-payload by-ref param — what a
                // VIVIFIED out-variable always is. Hand over an untagged scratch
                // slot and re-box afterwards; passing the cell slot itself makes
                // the callee dereference the tag bits and `$obj->fill(1, $out)`
                // read back float(6.36E-314).
                $out .= $this->emitByRefCellUnboxArg($a, $ptypes[$ai + 1] ?? null, $this->byRefArgErrCtx($fallback . '__' . $mc->method, $ai + ($fbStatic ? 0 : 1)));
                $argList .= ', i64 ' . $this->lastValue;
                $reboxSlots[] = $this->refBoxSlot;
                $reboxTmps[] = $this->refBoxTmp;
                $addrLoad[$ai + 1] = $ptypes[$ai + 1] ?? $a->type;
            } elseif ($this->argIsByRef($mask, $ai + 1, $a)
                && $this->isByRefAddressable($a)
                && $this->byRefNeedsCellBox($a, $ptypes, $ai + 1)
            ) {
                // A raw lvalue handed to a `mixed &$var` param: box into a
                // scratch cell and put back what the callee left. Without it
                // `PDOStatement::bindParam(mixed &$var)` read an `int 3` as
                // float(1.5E-323) and bound that.
                $out .= $this->emitByRefCellBox($a);
                $argList .= ', i64 ' . $this->lastValue;
                $cellBoxSlots[] = $this->refBoxSlot;
                $cellBoxTmps[] = $this->refBoxTmp;
                $cellBoxTypes[] = $a->type;
                $addrLoad[$ai + 1] = Type::cell();
            } elseif ($this->argIsByRef($mask, $ai + 1, $a)) {
                $out .= $this->emitByRefArg($a);
                $argList .= ', i64 ' . $this->lastValue;
                $addrLoad[$ai + 1] = $a->type;
            } elseif ($mask[$ai + 1] ?? false) {
                $out .= $this->emitRefValueSlot($a, $ptypes[$ai + 1] ?? null, $mc->srcArgc, $ai, $ahmask[$ai + 1] ?? false,
                    $fallback . '__' . $mc->method, $ai + 1);
                $argList .= ', i64 ' . $this->lastValue;
                $refSlotDrops .= $this->lastRefSlotDrop;
            } elseif (($tmask[$ai + 1] ?? false) && $a->type->kind !== Type::KIND_CELL) {
                // A tagged (mixed/union) param: NaN-box the arg by its static
                // type so the callee reads its runtime tag — mirrors the
                // free-function call path (else a `mixed $x` method param
                // receives a raw array/string and mis-reads it).
                $out .= $this->emitArgCollectingLitElems($a, null, false);
                $this->cellifyMoveBlocked = true;
                $out .= $this->boxToCell($a->type, $a);
                $this->cellifyMoveBlocked = false;
                $argList .= ', i64 ' . $this->lastValue;
                $argOutTypes[$ai + 1] = Type::cell();
                // What the box left behind is the CALLER's — a rebuilt cell
                // array or a re-tagged fresh string ({@see emitStaticCall}).
                $cellBoxDrops[] = [$a, $this->lastValue];
            } elseif ($this->cellArrayParamNeedsBoxing($ptypes[$ai + 1] ?? null, $a->type)) {
                // A concrete-element array (vec[int] …) passed to a cell-element
                // array param (`mixed[]`): rebuild it with each element boxed,
                // then untag the resulting array cell back to the raw vec[cell]
                // pointer the param ABI expects. This is the reflection
                // invokeArgs / newInstanceArgs path — the only way a runtime
                // array reaches a trampoline's `vec[cell]` args param, and it
                // cannot go through Monomorphize (a method param is never
                // specialized; the indirect trampoline call is invisible anyway).
                $out .= $this->emitArgCollectingLitElems($a, null, false);
                $out .= $this->boxToCell($a->type, $a);
                // The rebuild is a fresh +1 the callee only borrows:
                // `$this->f($lines)` with `f(array $b)` leaked the copy and one
                // ref on every element, per call — HoistAllocas alone held
                // every line of the module's IR.
                $cellBoxDrops[] = [$a, $this->lastValue];
                $raw = $this->ssa->allocReg();
                $out .= '  ' . $raw . ' = and i64 ' . $this->lastValue
                      . ", 281474976710655\n";   // PAYLOAD_MASK: array cell → raw ptr
                $argList .= ', i64 ' . $raw;
            } else {
                $litMark = \count($this->litElemDropRegs);
                $out .= $this->emitArgCollectingLitElems($a, $ptypes[$ai + 1] ?? null);
                $out .= $this->coerceToI64();
                // A fresh CELL temp is dropped by its TAGGED word ({@see
                // EmitLlvmCalls::emitCall}, same arm).
                $cellTmp = $this->isFreshCellTemp($a);
                if ($cellTmp) { $cellArgTemps[] = $this->lastValue; }
                // A CELL arg crosses TAGGED and each arm unboxes it to its own
                // parameter ({@see vdArmArgs}). Unboxed here, against the
                // FALLBACK's signature, the tag was gone before the arm that
                // actually runs could read it: php-cs-fixer's erased
                // `$this[$i]->equals($edge)` picked `Signature::equals(obj)`,
                // stripped a string cell to its payload, and the Token arm
                // re-boxed that string as an OBJECT.
                $pt = $ptypes[$ai + 1] ?? null;
                if ($a->type->kind === Type::KIND_CELL) {
                    if ($pt !== null) {
                        $this->checkCellSink('call_arg', $pt, $a, $a);
                    } else {
                        $this->checkCellSinkUnchecked();
                    }
                    $argOutTypes[$ai + 1] = Type::cell();
                } else {
                    $out .= $this->unboxCellArg($a, $ptypes, $ai + 1, $ahmask);
                    $cso = $this->takeCellStrArgOwn();
                    if ($cso !== '') { $argTemps[] = $cso; }
                    $argOutTypes[$ai + 1] = $a->type;
                }
                $argList .= ', i64 ' . $this->lastValue;
                if ($cellTmp) {
                    // ★ ALREADY released — by the TAGGED word recorded above.
                    // `freshRcArgFlavor` answers 'cell' for this very node, so
                    // asking it here as well dropped one temp TWICE. The arms
                    // are EXCLUSIVE, exactly as {@see EmitLlvmCalls::emitCall}
                    // spells them; written as three independent `if`s they
                    // freed the string a task had just returned, and
                    // `async_sleep_transparent` printed `results:` where php
                    // prints `results: a,b,c` — 11 async/http cases from one
                    // missing `elseif`.
                } elseif ($this->takeScalarStrArgTemp() || $this->isFreshStringTemp($a)) {                    $argTemps[] = $this->lastValue;
                } else {
                    // …and the rc temp, on the terms the CONSTRUCTOR path
                    // ({@see emitNew}) and the free-function one ({@see
                    // EmitLlvmCalls::emitCall}) have always taken it: a fresh
                    // obj / vec / assoc handed to a callee that only BORROWS it
                    // has no other owner, so nothing gave its +1 back.
                    //
                    // A STATIC factory is how the whole AST is built —
                    // `Stmt::block_($p->parseBlock(), $line)` — which is why
                    // every `Parser\Ast\*` and `Compile\Mir\*` class freed ZERO
                    // objects while `Lexer\Token`, built with `new`, freed 93.5%.
                    // The RECEIVER of a method call already had this ({@see
                    // emitMethodCallInner's recvFlavor); its ARGUMENTS did not.
                    $rf = (\Compile\Debug::$rcCtorArgTemp
                        && \str_contains(\Compile\Debug::$rcArgTemp, 'm'))
                        ? $this->freshRcArgFlavor($a) : '';
                    if ($rf !== '') {
                        $rcArgRegs[] = $this->lastValue;
                        $rcArgFlavs[] = $this->coOwnedArgFlavor($rf, $ptypes, $mask, $ai + 1);
                    }
                    $this->takeLitElemDrops($litMark, $rf !== '', $rcArgRegs, $rcArgFlavs, $this->lastValue);
                }
                $this->takeLitElemDrops($litMark, false, $rcArgRegs, $rcArgFlavs);
            }
            $ai = $ai + 1;
        }
        $this->trampArgNodes = [];
        $this->trampArgRegs = [];
        if (!$unboundPack) { $out .= $this->surplusArgEffects($fallback . '__' . $mc->method, $mc->args, $fbStatic ? 0 : 1); }
        // Pad omitted trailing optionals: a typed-receiver call (`$x->m()`)
        // isn't default-filled at lowering (class unknown pre-InferTypes),
        // so the callee would read an uninitialized arg register. Param 0 is
        // `$this`, so provided params cover indices [0 .. $ai].
        $out .= $this->emitDefaultArgPad($fallback . '__' . $mc->method, $fbStatic ? $ai : $ai + 1, true);
        $argList .= $this->lastPadArgs;
        // The fallback's by-ref pad slots are the site's: an arm that re-pads
        // leaves them holding the default, one that keeps them sees the
        // callee's write — either way this site releases them once.
        $refSlotDrops .= $this->lastPadDrops;
        // The pad above is the FALLBACK's. Record what the site really wrote so
        // a dispatch arm can cut back to it ({@see vdArmArity}).
        $this->vdSiteArgc = $ai + 1;

        // Virtual dispatch: if any descendant of the static type
        // resolves `$method` to a different class, switch on the
        // runtime class_id. Monomorphic sites stay direct calls.
        $cands = $this->selfAndDescendants($static);
        // A union receiver (`B|C`): candidates are exactly the union's atoms and
        // their descendants — a PRECISE set, not every class declaring the method
        // (the classless fallback below). The fallback impl is the first atom that
        // resolves it.
        $isUnion = $mc->object->type->kind === Type::KIND_UNION;
        if ($isUnion) {
            // Dedupe: atoms can be in a subclass relation (`A|B` with B extends
            // A), so A's descendants already include B — a duplicate class_id
            // would emit a duplicate switch case.
            $cands = [];
            $seen = [];
            foreach ($mc->object->type->atoms as $atom) {
                foreach ($this->selfAndDescendants($atom->class ?? '') as $d) {
                    if (!isset($seen[$d])) { $seen[$d] = true; $cands[] = $d; }
                }
            }
            if ($fallback === '' || $fallback === $static) {
                foreach ($mc->object->type->atoms as $atom) {
                    $r = $this->resolveMethodClass($atom->class ?? '', $mc->method);
                    if ($r !== '') { $fallback = $r; break; }
                }
            }
        }
        // Interface-typed / unknown receiver (e.g. `catch (\Throwable $e)`):
        // candidates are every class that resolves `$method`, since such
        // a receiver isn't reachable via the extends chain. The thrown
        // object's runtime class_id selects the right impl.
        if (!$isUnion && !isset($this->classes[$static])) {
            $firstImpl = '';
            \Compile\Stats::bump('dispatch.iface_sites', 1);
            \Compile\Stats::bump('dispatch.iface_classes_scanned', \count($this->classes));
            foreach ($this->methodHolders($mc->method) as $cn => $_decl) {
                $cands[] = $cn;
                if ($firstImpl === '') { $firstImpl = $cn; }
            }
            if ($fallback === $static && $firstImpl !== '') {
                $r = $this->resolveMethodClass($firstImpl, $mc->method);
                if ($r !== '') { $fallback = $r; }
            }
        }
        // Each candidate maps to the function honouring its own late-static
        // scope: a B object reaching A's LSB method runs `A__M__lsbB`. This
        // also makes inherited LSB methods polymorphic — distinct specialised
        // targets force the runtime class_id switch below even with no
        // override (so `static::` binds to the real object's class).
        $targets = [];
        $distinct = [];
        /** @var array<string, bool> $seenTargets */
        $seenTargets = [];
        $liveCands = [];
        // Symbols that are ERASED THUNKS (erasedEntry rewrote them): a thunk
        // already boxes its result to a cell, so the per-arm cell-boxing below
        // must NOT box it again (double-box → a raw int read as a NaN cell).
        $erasedSyms = [];
        foreach ($cands as $c) {
            $t = $this->resolveMethodClass($c, $mc->method);
            // A candidate that neither declares nor inherits the method is
            // unreachable at this call site (calling it when the runtime object
            // IS that class fatals in PHP), so it gets no switch case. This
            // arises from a broad `new $cls()` union whose atoms are every
            // ctor-arity match, most of which lack the invoked method — falling
            // back to an unrelated impl would emit a call to a `Class__method`
            // symbol that was never defined.
            if ($t === '') { continue; }
            $full = $this->lsbTarget($t, $mc->method, $c);
            // A REIFIED specialization reached through its erased origin: this
            // switch only exists because the receiver's static type is a
            // SUPERTYPE of the candidate (a spec has no subclasses of its own, so
            // a spec-typed receiver dispatches monomorphically and never gets
            // here). The site therefore reads the result — and passes its args —
            // in the ORIGIN's erased representation, which the spec's raw entry
            // does not speak. Call its erased thunk instead (see LowerReify).
            $fullPre = $full;
            $full = $this->erasedEntry($c, $static, $mc->method, $full);
            if ($full !== $fullPre) { $erasedSyms[$full] = true; }
            // An ABSTRACT method (declared, no emitted body) has no function —
            // an abstract class is never instantiated, so its switch case is
            // dead and would reference an undefined symbol. Drop the candidate.
            if (!$this->hasEmittedFunction($full)) { continue; }
            $liveCands[] = $c;
            $targets[$c] = $full;
            if (!isset($seenTargets[$full])) { $seenTargets[$full] = true; $distinct[] = $full; }
        }
        \Compile\Stats::bump('dispatch.arms_emitted', \count($distinct));
        $fallbackFull = $this->lsbTarget($fallback, $mc->method, $static);
        // The static receiver's own method may be abstract (`$this->m()` inside
        // an abstract base) — fall back to a concrete implementation.
        if (!$this->hasEmittedFunction($fallbackFull)) {
            $fallbackFull = $distinct[0] ?? $fallbackFull;
        }
        $btName = '';
        if ($this->rt->needsBacktrace) {
            // Push a bare method-name placeholder + the call-site line. The
            // callee overwrites the name with "Class->method" at its entry
            // (a stable receiver class isn't available here under the self-host).
            $btName = $mc->method;
            $out .= $this->btPush($btName, $n->line);
        }
        $faCands = $distinct;
        $faCands[] = $fallbackFull;
        $out .= $this->faPushAny($faCands, $mc->srcArgc, $mc->args, 1, $this->spreadTail[0] ?? '');
        // A CELL result over candidates whose declared returns disagree: each
        // dispatch arm boxes its raw return by its own type (a mixed-repr raw
        // merge would mis-read). The result is then a uniform self-describing cell.
        $boxCell = $n->type->kind === Type::KIND_CELL;
        $this->vdWiden = $widen;
        $this->vdAddrLoad = $addrLoad;
        $oldVdUnbound = $this->vdUnbound;
        $oldVdRecvSite = $this->vdRecvSite;
        $this->vdUnbound = $unboundPack;
        $this->vdRecvSite = true;
        // The call's own temps are listed for an unwind, which skips the releases below.
        [$tmpIr, $tmpHeld] = $this->ehTmpPushAll($rcArgRegs, $rcArgFlavs);
        $out .= $tmpIr;
        $tmpFrom = \strlen($out);
        if (\count($distinct) <= 1) {
            $sym = $distinct[0] ?? $fallbackFull;
            // The fallback is derived from the static type before the candidate
            // scan.  For an erased/optional/abstract method it can therefore be
            // a plausible-looking name (notably plain `__get`) even though no
            // body was emitted.  Never put such a symbol into LLVM: clang treats
            // a call without a declaration in a split part as an invalid value,
            // and the final link would fail anyway.  The runtime-error path is
            // the PHP semantics for reaching an unavailable method.
            if (!$this->hasEmittedFunction($sym)) {
                if ($btName !== '') { $out .= $this->btPop(); }
                $out .= $this->ehTmpPop($tmpHeld);
                $this->spreadTail = null;
                $this->vdUnbound = $oldVdUnbound;
                $this->vdRecvSite = $oldVdRecvSite;
                $this->lastValue = '0';
                $this->lastValueType = 'i64';
                return $out;
            }
            // Absent-optional-dependency method call: no candidate resolved the
            // method AND the receiver's static class is genuinely ABSENT (never
            // compiled — an EventDispatcher / ext type that was not installed). A
            // real call is php's "undefined method" Error, and every such site is
            // dead null-guarded integration code. Degrade to null rather than a
            // direct call to an undefined `@manticore_<empty>__<method>` symbol (a
            // link error). The `!isset($this->classes[$static])` guard keeps this
            // OFF known classes — a legit trampoline / cross-module callee whose
            // sig is not in paramTypes must NOT be nulled (2-gen safety).
            if ($distinct === [] && !isset($this->sigs->paramTypes[$sym])
                && ($static === '' || !isset($this->classes[$static]))) {
                if ($btName !== '') { $out .= $this->btPop(); }
                $out .= $this->ehTmpPop($tmpHeld);
                $this->spreadTail = null;
                $this->vdUnbound = $oldVdUnbound;
                $this->vdRecvSite = $oldVdRecvSite;
                $this->lastValue = '0';
                $this->lastValueType = 'i64';
                return $out;
            }
            // The single resolved target need not be the one the arguments were
            // coerced for either (an erased receiver picks the fallback by
            // method name, then resolves exactly one live candidate).
            $out .= $this->vdArmArgs($argList, $argOutTypes, $this->sigs->paramTypes[$sym] ?? [], $sym);
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call i64 @manticore_' . $this->mangle($sym)
                  . '(' . $this->vdArmList . ")\n";
            $out .= $this->derefByRefReturn($sym, $reg) . $this->vdArmDrops;
            $reg = $this->lastValue;
            // An erased thunk already returns a cell; boxing it again double-boxes.
            if ($boxCell && !isset($erasedSyms[$sym])) {
                $out .= $this->boxDispatchReturn($reg, $this->sigs->returnType[$sym] ?? null);
                $reg = $this->lastValue;
            }
        } else {
            $out .= $this->emitVirtualDispatch($thisArg, $argList, $liveCands, $targets, $fallbackFull, $mc->method, $boxCell, $erasedSyms, $argOutTypes);
            $reg = $this->vdResult;
        }
        if ($tmpHeld > 0) { $out = \substr($out, 0, $tmpFrom) . $this->ehTmpMarkCalls(\substr($out, $tmpFrom)); }
        $this->spreadTail = null;
        $this->vdWiden = [];
        $this->vdAddrLoad = [];
        $this->vdUnbound = $oldVdUnbound;
        $this->vdRecvSite = $oldVdRecvSite;
        if ($btName !== '') { $out .= $this->btPop(); }
        $out .= $refSlotDrops;
        $out .= $this->emitByRefCellRebox($reboxSlots, $reboxTmps);
        $out .= $this->freeStrArgTemps($argTemps);
        foreach ($cellArgTemps as $ct) { $out .= $this->rcReleaseReg($ct, 'cell'); }
        $rci = 0;
        foreach ($rcArgRegs as $rg) {
            $out .= $this->rcReleaseReg($rg, $rcArgFlavs[$rci]);
            $rci = $rci + 1;
        }
        $out .= $this->ehTmpPop($tmpHeld);
        foreach ($cellBoxDrops as $cbd) {
            $out .= $this->cellBoxTempDrop($cbd[0]->type, $cbd[1], $cbd[0]);
        }
        $ci = 0;
        foreach ($cellBoxTmps as $ctmp) {
            $out .= $this->emitByRefCellWriteBack($ctmp, $cellBoxSlots[$ci], $cellBoxTypes[$ci]);
            $ci = $ci + 1;
        }
        // The RECEIVER temp. `f()->m()` evaluates `f()` into `$thisArg`, hands it
        // over as `$this`, and until now dropped it on the floor — one leaked
        // object per execution, on the single most common shape in a Symfony or
        // Doctrine call chain. Argument position has released its fresh temps
        // since forever; this is the same rule for the receiver, using the same
        // predicate (freshRcArgFlavor) and the same helper (rcReleaseReg).
        //
        // Placed AFTER the call and after the by-ref write-backs, so the callee
        // has finished reading `$this`. Safe for a fluent `return $this`: a
        // borrowed obj return is retained by the callee, so the result carries a
        // reference of its own.
        if ($recvFlavor !== '') { $out .= $this->rcReleaseReg($recvWord, $recvFlavor); }
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        if ($n->type->kind === Type::KIND_FLOAT) {
            $regF = $this->ssa->allocReg();
            $out .= '  ' . $regF . ' = bitcast i64 ' . $reg . " to double\n";
            $this->lastValue = $regF;
            $this->lastValueType = 'double';
        }
        if ($n->type->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
        }
        return $out;
    }

    /**
     * Release fresh string-temp call args (collected as i64 carriers) now
     * the callee has read + retained any it kept. Shared by emitCall /
     * emitNewObj / emitMethodCall / emitStaticCall.
     * @param string[] $i64regs
     */
    private function freeStrArgTemps(array $i64regs): string
    {
        $out = '';
        foreach ($i64regs as $tv) {
            $tp = $this->ssa->allocReg();
            $out .= '  ' . $tp . ' = inttoptr i64 ' . $tv . " to ptr\n";
            $out .= '  call void @__mir_rc_release_str(ptr ' . $tp . ")\n";
            $this->rt->needsStrRc = true;
        }
        return $out;
    }

    private function emitUnionPropertyAccess(PropertyAccess_ $pa): string
    {
        $atoms = $pa->object->type->atoms;
        $offByClass = [];
        $firstOff = -1;
        $agree = true;
        foreach ($atoms as $atom) {
            $ac = $atom->class ?? '';
            $cd = $this->classes[$ac] ?? null;
            $o = $cd !== null ? $cd->propertyOffset($pa->property) : -1;
            if ($o < 0) { $o = 16; }
            $offByClass[$ac] = $o;
            if ($firstOff === -1) { $firstOff = $o; }
            elseif ($firstOff !== $o) { $agree = false; }
        }
        if ($pa->initCheck) {
            foreach ($atoms as $atom) {
                $cd = $this->classes[$atom->class ?? ''] ?? null;
                if ($cd !== null && $cd->propertyOffset($pa->property) === -1) { $agree = false; }
            }
        }
        // A get hook answers for its class (and the subclasses it is copied down to), as on the typed path.
        $hooks = $this->hookPropHolders($pa->property, 'get');
        $out = $this->emitNode($pa->object);
        $out .= $this->coerceToPtr();
        $objPtr = $this->lastValue;
        if ($agree && !$this->unionReachesHook($atoms, $hooks)) {
            $gep = $this->ssa->allocReg();
            $out .= '  ' . $gep . ' = getelementptr inbounds i8, ptr ' . $objPtr
                  . ', i64 ' . (string)$firstOff . "\n";
            $loaded = $this->ssa->allocReg();
            $out .= '  ' . $loaded . ' = load i64, ptr ' . $gep . "\n";
            $this->lastValue = $loaded;
            $this->lastValueType = 'i64';
            return $out;
        }
        $out .= $this->emitLoadClassId($objPtr);
        $cid = $this->classIdReg;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $endL = $this->ssa->allocLabel('up.end');
        $defL = $this->ssa->allocLabel('up.def');
        $switch = '  switch i64 ' . $cid . ', label %' . $defL . " [\n";
        $bodies = '';
        $seen = [];
        foreach ($atoms as $atom) {
            $ac = $atom->class ?? '';
            foreach ($this->selfAndDescendants($ac) as $c) {
                $cd = $this->classes[$c] ?? null;
                if ($cd === null || isset($seen[$c])) { continue; }
                $seen[$c] = true;
                $caseL = $this->ssa->allocLabel('up.case');
                $switch .= '    i64 ' . (string)$cd->classId . ', label %' . $caseL . "\n";
                $bodies .= $caseL . ":\n";
                if ($pa->initCheck && !isset($hooks[$c]) && $cd->propertyOffset($pa->property) === -1
                    && !$cd->usesBag() && $this->resolveMethodClass($c, '__get') === '') {
                    $bodies .= $this->emitUndefinedProp($objPtr, $pa->property) . '  br label %' . $defL . "\n";
                    continue;
                }
                if (isset($hooks[$c])) {
                    $oi = $this->ssa->allocReg();
                    $hv = $this->ssa->allocReg();
                    $bodies .= '  ' . $oi . ' = ptrtoint ptr ' . $objPtr . " to i64\n";
                    $bodies .= '  ' . $hv . ' = call i64 @manticore_' . $this->mangle($hooks[$c]) . '(i64 ' . $oi . ")\n";
                    $this->lastValue = $hv;
                    $this->lastValueType = 'i64';
                    $bodies .= $this->hookResultAs($hooks[$c], $pa->type) . $this->coerceToI64();
                    $bodies .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
                    $bodies .= '  br label %' . $endL . "\n";
                    continue;
                }
                $g = $this->ssa->allocReg();
                $bodies .= '  ' . $g . ' = getelementptr inbounds i8, ptr ' . $objPtr
                         . ', i64 ' . (string)$offByClass[$ac] . "\n";
                $vv = $this->ssa->allocReg();
                $bodies .= '  ' . $vv . ' = load i64, ptr ' . $g . "\n";
                $bodies .= $this->freshArmRetain($pa, $vv);
                $bodies .= '  store i64 ' . $vv . ', ptr ' . $res . "\n";
                $bodies .= '  br label %' . $endL . "\n";
            }
        }
        $switch .= "  ]\n";
        $out .= $switch . $bodies;
        $gd = $this->ssa->allocReg();
        $out .= $defL . ":\n";
        $out .= '  ' . $gd . ' = getelementptr inbounds i8, ptr ' . $objPtr
              . ', i64 ' . (string)$firstOff . "\n";
        $vd = $this->ssa->allocReg();
        $out .= '  ' . $vd . ' = load i64, ptr ' . $gd . "\n";
        $out .= $this->freshArmRetain($pa, $vd);
        $out .= '  store i64 ' . $vd . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $loaded = $this->ssa->allocReg();
        $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $loaded;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * A slot arm of a read that {@see \Compile\Mir\Ownership::hookFreshRead} calls fresh (a hook arm hands back a +1):
     * the slot's value gets the same +1, so every arm agrees.
     */
    private function freshArmRetain(PropertyAccess_ $pa, string $reg): string
    {
        if (!$this->own->hookFreshRead($pa)) { return ''; }
        if ($pa->type->kind === Type::KIND_CELL) { return $this->rcRetainReg($reg, 'cell'); }
        return $this->rcRetainByType($pa, $reg, $pa->type);
    }

    /**
     * Whether a union receiver can be an instance of a class in $hooks (an atom or a subclass of one).
     * @param Type[] $atoms
     * @param array<string,string> $hooks
     */
    private function unionReachesHook(array $atoms, array $hooks): bool
    {
        if ($hooks === []) { return false; }
        foreach ($atoms as $atom) {
            foreach ($this->selfAndDescendants($atom->class ?? '') as $c) {
                if (isset($hooks[$c])) { return true; }
            }
        }
        return false;
    }

    /** The set-hook symbol class `$cls` runs for a union store, or ''. */
    private function unionSetHook(string $cls, \Compile\Mir\StoreProperty $n): string
    {
        $cd = $this->classes[$cls] ?? null;
        if ($n->bypassHook || $cd === null || !isset($cd->propHooks[$n->property])) { return ''; }
        $hk = $cd->propHooks[$n->property];
        return ($hk['set'] !== '' && !$this->insideOwnHook($hk)) ? $hk['set'] : '';
    }

    /** `$union->prop = v` — the store analogue of {@see emitUnionPropertyAccess}.
     *  Writes the value to the correct slot: one offset when every atom agrees,
     *  else a runtime class_id switch to each atom's offset. The value is co-owned
     *  (rc retain) once, before the store, since the object now holds a reference. */
    private function emitUnionStoreProperty(\Compile\Mir\StoreProperty $n): string
    {
        $atoms = $n->object->type->atoms;
        $offByClass = [];
        $firstOff = -1;
        $agree = true;
        foreach ($atoms as $atom) {
            $ac = $atom->class ?? '';
            $cd = $this->classes[$ac] ?? null;
            $o = $cd !== null ? $cd->propertyOffset($n->property) : -1;
            if ($o < 0) { $o = 16; }
            $offByClass[$ac] = $o;
            if ($firstOff === -1) { $firstOff = $o; }
            elseif ($firstOff !== $o) { $agree = false; }
            // An init bit is per class tree: mark it in the class's own arm.
            if ($cd !== null && $cd->initMapBit($n->property) >= 0) { $agree = false; }
            // A set hook replaces the write: that class takes its own arm.
            foreach ($this->selfAndDescendants($ac) as $hc) {
                if ($this->unionSetHook($hc, $n) !== '') { $agree = false; }
            }
        }
        $out = $this->emitNode($n->object);
        $out .= $this->coerceToPtr();
        $objPtr = $this->lastValue;
        $out .= $this->emitNode($n->value);
        $out .= $this->coerceToI64();
        $val = $this->lastValue;
        // The object co-owns the value once it is stored: a retain per STORING
        // arm (a hook arm hands the value to the hook, which borrows it).
        if ($agree) {
            $out .= $this->rcRetainByType($n->value, $val, $n->type, 4);
            $gep = $this->ssa->allocReg();
            $out .= '  ' . $gep . ' = getelementptr inbounds i8, ptr ' . $objPtr
                  . ', i64 ' . (string)$firstOff . "\n";
            $out .= '  store i64 ' . $val . ', ptr ' . $gep . "\n";
            $this->lastValue = $val;
            $this->lastValueType = 'i64';
            return $out;
        }
        $out .= $this->emitLoadClassId($objPtr);
        $cid = $this->classIdReg;
        $endL = $this->ssa->allocLabel('us.end');
        $defL = $this->ssa->allocLabel('us.def');
        $switch = '  switch i64 ' . $cid . ', label %' . $defL . " [\n";
        $bodies = '';
        $seen = [];
        foreach ($atoms as $atom) {
            $ac = $atom->class ?? '';
            foreach ($this->selfAndDescendants($ac) as $c) {
                $cd = $this->classes[$c] ?? null;
                if ($cd === null || isset($seen[$c])) { continue; }
                $seen[$c] = true;
                $caseL = $this->ssa->allocLabel('us.case');
                $switch .= '    i64 ' . (string)$cd->classId . ', label %' . $caseL . "\n";
                $bodies .= $caseL . ":\n";
                $hookSym = $this->unionSetHook($c, $n);
                if ($hookSym !== '') {
                    $hi = $this->ssa->allocReg();
                    $hr = $this->ssa->allocReg();
                    $bodies .= '  ' . $hi . ' = ptrtoint ptr ' . $objPtr . " to i64\n";
                    $bodies .= '  ' . $hr . ' = call i64 @manticore_' . $this->mangle($hookSym)
                              . '(i64 ' . $hi . ', i64 ' . $val . ")\n";
                    $bodies .= '  br label %' . $endL . "\n";
                    continue;
                }
                $bodies .= $this->rcRetainByType($n->value, $val, $n->type, 4);
                $g = $this->ssa->allocReg();
                $bodies .= '  ' . $g . ' = getelementptr inbounds i8, ptr ' . $objPtr
                         . ', i64 ' . (string)$offByClass[$ac] . "\n";
                $bodies .= '  store i64 ' . $val . ', ptr ' . $g . "\n";
                $bodies .= $this->emitInitMark($objPtr, $cd, $n->property, $offByClass[$ac]);
                $bodies .= '  br label %' . $endL . "\n";
            }
        }
        $switch .= "  ]\n";
        $out .= $switch . $bodies;
        $gd = $this->ssa->allocReg();
        $out .= $defL . ":\n";
        $out .= $this->rcRetainByType($n->value, $val, $n->type, 4);
        $out .= '  ' . $gd . ' = getelementptr inbounds i8, ptr ' . $objPtr
              . ', i64 ' . (string)$firstOff . "\n";
        $out .= '  store i64 ' . $val . ', ptr ' . $gd . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $this->lastValue = $val;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * Byte offset of `$prop` on `$objExpr`, resolved through the
     * object's inferred `obj<Class>` type and the class table.
     * Falls back to offset 16 (first slot) when the class is
     * unknown — keeps codegen progressing rather than aborting,
     * though such a fallback only stays correct for single-property
     * classes.
     */
    /**
     * The ClassDef whose layout an `$obj->prop` access resolves against, or null.
     * The same walk `propertyOffset` does — the width of a slot and the offset of
     * a slot must never be read from different classes.
     */
    private function slotHolder(Node $objExpr, string $prop): ?ClassDef { return $this->own->propHolder($objExpr, $prop); }

    /**
     * Whether the slot behind `$objExpr->$prop` holds a RAW array pointer.
     *
     * True for a declared array type AND for a bare `array` hint that erased to
     * KIND_UNKNOWN — the latter is the case the store path has to know about,
     * since `unboxCellToType` has nothing to unbox an `unknown` to and would
     * leave a NaN-tagged word in a slot every reader inttoptr's directly. The
     * hint is read from the SAME ClassDef the offset and width come from
     * ({@see slotHolder}), and `emitObjClone` uses the identical predicate to
     * decide that an array property is copied rather than co-owned.
     */
    /**
     * The destination type a property store's OWNERSHIP is decided by — the
     * declared property type, except that an array-hinted slot whose hint erased
     * to KIND_UNKNOWN answers `vec[unknown]` so it still reads as rc-managed.
     *
     * ⚠ The ONE owner of that question, for the same reason
     * {@see EmitLlvmArrays::storeElemBoxesValue} is: {@see emitStoreProperty}
     * reads it to emit the retain and {@see \Compile\Mir\Ownership::containerStoreRetains}
     * reads it to decide the source local's scope-exit release. Two copies drift,
     * and a drift here is a leak (pass says borrowed, emitter retains) or a
     * double free.
     *
     * Why the array hint has to be recovered at all: a bare `array` / `?array`
     * hint lowers to KIND_UNKNOWN, and a CONSTRUCTOR's parameter is erased too —
     * a `new C(…)` site never feeds the call-site element refinement that a
     * method call does. Both sides then looked non-rc, the store took NO
     * reference, and the object held a BORROWED buffer that the caller's
     * scope-exit release freed. The same store written as a method retains.
     */
    private function propStoreRetainType(\Compile\Mir\StoreProperty $n): ?Type { return $this->own->propStoreRetainType($n); }

    /**
     * The release flavor for the value a property store OVERWRITES:
     * {@see \Compile\Mir\Ownership::propSlotDropFlavor}, deepened to `…own` when
     * this module's census proved the slot owns one ref per element.
     */
    private function propSlotDropsOldValue(\Compile\Mir\StoreProperty $n, ?Type $propType): string
    {
        $flavor = $this->own->propSlotDropFlavor($n, $propType);
        if (!$this->isOwnElemFlavor($flavor)) { return $flavor; }
        // The slot owns one element ref per element (every store hands it a
        // reference that carries them — {@see EmitLlvm::$propOwnElem}), so it
        // gives one back on EVERY release. Without this the drop runs at rc > 0
        // whenever anything else holds the buffer, returns NOTHING, and strands
        // the ref its own store's retain took: `$m = build(); $h->set($m);` in a
        // loop leaked every key and value while the buffer itself was reclaimed.
        $key = $this->cellPropKey($n->object->type->class ?? '', $n->property);
        if (isset($this->propOwnElem[$key])
            && !isset($this->propOwnElemVeto[$key])
            && !isset($this->propOwnElemVeto[$n->property])
            && $this->propOwnElem[$key] === $flavor) {
            return $flavor . 'own';
        }
        return $flavor;
    }

    private function slotIsArrayHinted(Node $objExpr, string $prop, ?Type $propType): bool
    {
        if ($propType !== null && $propType->isArray()) { return true; }
        $cd = $this->slotHolder($objExpr, $prop);
        if ($cd === null) { return false; }
        return $cd->propertyArrayHinted[$prop] ?? false;
    }

    /**
     * Load a property slot at its declared WIDTH, widened back to the carrier.
     *
     * A full-word slot is a plain `load i64` — what every property was before
     * `#[TypeDef(repr: …)]` could narrow one. A narrow slot loads exactly its own
     * bytes and widens: sign-extending for `i8`/`i16`/`i32`, zero-extending for
     * the unsigned reprs, and `fpext`ing an `f32` back to the double the rest of
     * the compiler works in. The VALUE the program sees is identical either way —
     * only the bytes on the heap differ, which is the whole point.
     */
    private function emitSlotLoad(string $gep, ?ClassDef $cd, string $prop, Type $t): string
    {
        $w = $cd !== null ? $cd->propertyWidth($prop) : 8;
        if ($w === 8) {
            $reg = $this->ssa->allocReg();
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
            return '  ' . $reg . ' = load i64, ptr ' . $gep . ($this->nbufSlotTag ? $this->nbufTbaa(false) : '') . "\n";
        }
        // ALWAYS hands back i64 BITS, exactly as a full-word load does — every
        // caller then applies its own coercion (a float property bitcasts, an
        // object property masks the tag). An f32 that arrived here as a `double`
        // would be bitcast a second time and come out as garbage.
        if ($cd->propertyFloat32[$prop] ?? false) {
            $f = $this->ssa->allocReg();
            $d = $this->ssa->allocReg();
            $bits64 = $this->ssa->allocReg();
            $this->lastValue = $bits64;
            $this->lastValueType = 'i64';
            return '  ' . $f . ' = load float, ptr ' . $gep . "\n"
                 . '  ' . $d . ' = fpext float ' . $f . " to double\n"
                 . '  ' . $bits64 . ' = bitcast double ' . $d . " to i64\n";
        }
        $bits = (string)($w * 8);
        $nreg = $this->ssa->allocReg();
        $ext = $this->ssa->allocReg();
        $op = ($cd->propertySigned[$prop] ?? false) ? 'sext' : 'zext';
        $this->lastValue = $ext;
        $this->lastValueType = 'i64';
        return '  ' . $nreg . ' = load i' . $bits . ', ptr ' . $gep . "\n"
             . '  ' . $ext . ' = ' . $op . ' i' . $bits . ' ' . $nreg . " to i64\n";
    }

    /**
     * Store into a property slot at its declared WIDTH. The value arrives as the
     * carrier (i64, or a double for a float) and is truncated to the slot.
     *
     * Truncation is not a loss the program can observe: a `#[TypeDef]` value can
     * only have come from its own normaliser, which is what put it in range.
     */
    private function emitSlotStore(string $gep, ?ClassDef $cd, string $prop, string $val): string
    {
        $w = $cd !== null ? $cd->propertyWidth($prop) : 8;
        if ($w === 8) {
            return '  store i64 ' . $val . ', ptr ' . $gep . "\n";
        }
        if ($cd->propertyFloat32[$prop] ?? false) {
            $d = $this->ssa->allocReg();
            $f = $this->ssa->allocReg();
            return '  ' . $d . ' = bitcast i64 ' . $val . " to double\n"
                 . '  ' . $f . ' = fptrunc double ' . $d . " to float\n"
                 . '  store float ' . $f . ', ptr ' . $gep . "\n";
        }
        $bits = (string)($w * 8);
        $t = $this->ssa->allocReg();
        return '  ' . $t . ' = trunc i64 ' . $val . ' to i' . $bits . "\n"
             . '  store i' . $bits . ' ' . $t . ', ptr ' . $gep . "\n";
    }

    /**
     * The init-bitmap word and mask of `$prop` on `$objPtr` ({@see
     * \Compile\MemoryAbi::INIT_MAP_SLOT_BYTES}): `[wordPtrReg, maskReg]`, with the
     * IR in `$out`; null when `$cd`'s tree does not track `$prop`. `$off` is the
     * slot's static offset, or -1 to derive the bit from `$gep` at run time (a
     * base-typed slot whose holders disagree on the offset).
     *
     * @return array{0:string,1:string}|null
     */
    private function initMapWordOf(string $objPtr, ?ClassDef $cd, string $prop, int $off, string $gep, string &$out): ?array
    {
        if ($cd === null || $cd->initMapOffset < 0 || !isset($cd->initMapProps[$prop])) { return null; }
        $hdr = $cd->headerSize();
        $stride = \Compile\MemoryAbi::INIT_MAP_SLOT_BYTES;
        $wbits = \Compile\MemoryAbi::INIT_MAP_WORD_BITS;
        if ($off >= 0) {
            if ($off < $hdr) { return null; }
            $bit = \intdiv($off - $hdr, $stride);
            if (\intdiv($bit, $wbits) >= $cd->initMapWords) { return null; }
            $wp = $this->ssa->allocReg();
            $out .= '  ' . $wp . ' = getelementptr inbounds i8, ptr ' . $objPtr . ', i64 '
                  . (string)($cd->initMapOffset + 8 * \intdiv($bit, $wbits)) . "\n";
            return [$wp, (string)(1 << ($bit % $wbits))];
        }
        if ($gep === '') { return null; }
        $gi = $this->ssa->allocReg();
        $oi = $this->ssa->allocReg();
        $d = $this->ssa->allocReg();
        $b = $this->ssa->allocReg();
        $out .= '  ' . $gi . ' = ptrtoint ptr ' . $gep . " to i64\n";
        $out .= '  ' . $oi . ' = ptrtoint ptr ' . $objPtr . " to i64\n";
        $out .= '  ' . $d . ' = sub i64 ' . $gi . ', ' . $oi . "\n";
        $out .= '  ' . $b . ' = sub i64 ' . $d . ', ' . (string)$hdr . "\n";
        $bi = $this->ssa->allocReg();
        $out .= '  ' . $bi . ' = udiv i64 ' . $b . ', ' . (string)$stride . "\n";
        $wi = $this->ssa->allocReg();
        $out .= '  ' . $wi . ' = udiv i64 ' . $bi . ', ' . (string)$wbits . "\n";
        // A word past the map is a slot this tree never tracks: aim at word 0
        // with an empty mask rather than out of the object.
        $inr = $this->ssa->allocReg();
        $out .= '  ' . $inr . ' = icmp ult i64 ' . $wi . ', ' . (string)$cd->initMapWords . "\n";
        $wsel = $this->ssa->allocReg();
        $out .= '  ' . $wsel . ' = select i1 ' . $inr . ', i64 ' . $wi . ", i64 0\n";
        $wo = $this->ssa->allocReg();
        $out .= '  ' . $wo . ' = mul i64 ' . $wsel . ", 8\n";
        $wo2 = $this->ssa->allocReg();
        $out .= '  ' . $wo2 . ' = add i64 ' . $wo . ', ' . (string)$cd->initMapOffset . "\n";
        $wp = $this->ssa->allocReg();
        $out .= '  ' . $wp . ' = getelementptr inbounds i8, ptr ' . $objPtr . ', i64 ' . $wo2 . "\n";
        $sh = $this->ssa->allocReg();
        $out .= '  ' . $sh . ' = urem i64 ' . $bi . ', ' . (string)$wbits . "\n";
        $m0 = $this->ssa->allocReg();
        $out .= '  ' . $m0 . ' = shl i64 1, ' . $sh . "\n";
        $m = $this->ssa->allocReg();
        $out .= '  ' . $m . ' = select i1 ' . $inr . ', i64 ' . $m0 . ", i64 0\n";
        return [$wp, $m];
    }

    /**
     * Flag every property access in `$n` that is a plain READ of the value
     * ({@see PropertyAccess_::$initCheck}); the base of an element write, a
     * reference, a by-ref argument, an `isset` / `unset` / `??` operand are
     * not — php vivifies or tests those instead of throwing. Unknown callees
     * count as by-ref: a missed check reads as before, a wrong one throws.
     */
    private function markInitReads(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_PROPERTY_ACCESS) {
            $n->initCheck = true;
            $this->markInitReads($n->object);
            return;
        }
        if ($k === Node::KIND_DYN_PROP) { $n->initCheck = true; }
        if ($k === Node::KIND_STORE_ELEMENT) {
            $this->markInitLvalue($n->array);
            $this->markInitReads($n->index);
            $this->markInitReads($n->value);
            return;
        }
        if ($k === Node::KIND_FOREACH && $n->byRef) {
            $this->markInitLvalue($n->array);
            $this->markInitReads($n->body);
            return;
        }
        if ($k === Node::KIND_NULLCOALESCE) {
            $this->markInitQuiet($n->left);
            $this->markInitReads($n->right);
            return;
        }
        if ($k === Node::KIND_ISSET) {
            foreach (\Compile\Mir\Walk::children($n) as $c) { $this->markInitQuiet($c); }
            return;
        }
        if ($k === Node::KIND_REF_ADDR || $k === Node::KIND_REF_CELL
            || $k === Node::KIND_UNSET) {
            foreach (\Compile\Mir\Walk::children($n) as $c) { $this->markInitLvalue($c); }
            return;
        }
        if ($k === Node::KIND_CALL || $k === Node::KIND_METHOD_CALL || $k === Node::KIND_STATIC_CALL
            || $k === Node::KIND_NEW_OBJ || $k === Node::KIND_INVOKE || $k === Node::KIND_NEW_DYN_OBJ) {
            $mask = $this->initArgRefMask($n);
            $args = $n->args;
            /** @var array<int, bool> $isArg */
            $isArg = [];
            foreach ($args as $i => $a) {
                $isArg[\spl_object_id($a)] = true;
                if ($mask === null || ($mask[$i] ?? false)) { $this->markInitLvalue($a); }
                else { $this->markInitReads($a); }
            }
            foreach (\Compile\Mir\Walk::children($n) as $c) {
                if (!isset($isArg[\spl_object_id($c)])) { $this->markInitReads($c); }
            }
            return;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) { $this->markInitReads($c); }
    }

    /** {@see markInitReads} under `??` / `isset`: php is silent about the whole property / element chain,
     *  a nullsafe desugar included. */
    private function markInitQuiet(Node $n): void
    {
        if ($n->kind === Node::KIND_PROPERTY_ACCESS) {
            $this->markInitQuiet($n->object);
            return;
        }
        if ($n->kind === Node::KIND_DYN_PROP) {
            $this->markInitQuiet($n->object);
            $this->markInitReads($n->name);
            return;
        }
        if ($n->kind === Node::KIND_ARRAY_ACCESS) {
            $this->markInitQuiet($n->array);
            $this->markInitReads($n->index);
            return;
        }
        if ($n->kind === Node::KIND_TERNARY && $n->nullable) {
            $this->markInitReads($n->cond);
            if ($n->then !== null) { $this->markInitQuiet($n->then); }
            $this->markInitQuiet($n->else_);
            return;
        }
        if ($n->kind === Node::KIND_STORE_LOCAL && \str_starts_with($n->name, '__fb_')) {
            $this->markInitQuiet($n->value);
            return;
        }
        $this->markInitLvalue($n);
    }

    /** {@see markInitReads} for a node in WRITE position: its property / element
     *  chain is not read, the receivers and keys along it are. */
    private function markInitLvalue(Node $n): void
    {
        if ($n->kind === Node::KIND_PROPERTY_ACCESS) {
            $this->markInitReads($n->object);
            return;
        }
        if ($n->kind === Node::KIND_DYN_PROP) {
            $this->markInitReads($n->object);
            $this->markInitReads($n->name);
            return;
        }
        if ($n->kind === Node::KIND_ARRAY_ACCESS) {
            $this->markInitLvalue($n->array);
            $this->markInitReads($n->index);
            return;
        }
        // the co-owned base temp of `isset($this->p[$k])` ({@see SpillFreshBases}) tests, it does not read
        if ($n->kind === Node::KIND_STORE_LOCAL && \str_starts_with($n->name, '__fb_')) {
            $this->markInitLvalue($n->value);
            return;
        }
        $this->markInitReads($n);
    }

    /** Per-argument by-ref flags of a call, or null when the callee is not
     *  known well enough to say (then every argument counts as by-ref).
     *  @return bool[]|null */
    private function initArgRefMask(Node $n): ?array
    {
        $k = $n->kind;
        if ($k === Node::KIND_CALL) {
            $fn = $n->function;
            if (isset($this->sigs->refParams[$fn])) { return $this->sigs->refParams[$fn]; }
            $bare = $fn;
            $m = \strpos($bare, '$mono$');
            if ($m !== false) { $bare = \substr($bare, 0, $m); }
            $p = \strrpos($bare, '\\');
            if ($p !== false) { $bare = \substr($bare, $p + 1); }
            $bare = \strtolower($bare);
            if (\in_array($bare, NarrowScalarGuards::BYREF_BUILTINS, true)
                || \Compile\Mir\VecCopyOnAssign::mutatesArg0($bare)) { return null; }
            return [];
        }
        $cls = '';
        $method = '';
        if ($k === Node::KIND_METHOD_CALL) {
            $cls = $n->object->type->class ?? '';
            $method = $n->method;
        } elseif ($k === Node::KIND_STATIC_CALL) {
            $cls = $n->class;
            $method = $n->method;
        } elseif ($k === Node::KIND_NEW_OBJ) {
            $cls = $n->class;
            $method = '__construct';
        } else {
            return null;
        }
        $cls = \ltrim($cls, '\\');
        if ($cls === '' || !isset($this->classes[$cls])) { return null; }
        $decl = $this->resolveMethodClass($cls, $method);
        if ($decl === '') { return $k === Node::KIND_NEW_OBJ ? [] : null; }
        return $this->sigs->refParams[$decl . '__' . $method] ?? null;
    }

    /** Run the lazy initializer of the object `$objPtr`, if it has one pending. */
    private function emitLazyInitCall(string $objPtr, string $cls): string
    {
        $saved = $this->lastValue;
        $savedT = $this->lastValueType;
        $hn = '__lazyo' . \str_replace('%', '', (string)$this->ssa->allocReg());
        $hs = $this->ssa->allocReg();
        $this->locals->slots[$hn] = $hs;
        $out = $this->localVarSlot($hs);
        $w = $this->ssa->allocReg();
        $out .= '  ' . $w . ' = ptrtoint ptr ' . $objPtr . " to i64\n";
        $out .= '  store i64 ' . $w . ', ptr ' . $hs . "\n";
        $out .= $this->emitNode(new \Compile\Mir\Call('__mc_lazy_init',
            [new \Compile\Mir\LoadLocal($hn, Type::obj($cls))], Type::void()));
        $this->lastValue = $saved;
        $this->lastValueType = $savedT;
        return $out;
    }

    /** A write to an unset slot of a lazy ghost initializes it first: php's order, or the
     *  initializer would overwrite the new value. isset / `??` go through here too: they answer
     *  for the initialized object. Built-in code writes raw. */
    private function emitLazyStoreGate(string $objPtr, ?ClassDef $h, string $prop, int $off, string $gep): string
    {
        if (!$this->lazyHolder($h) || !$h->initChecked($prop)
            || $this->initReadsExempt($this->frame->name) || $this->frame->isPrelude) {
            return '';
        }
        $out = '';
        $c = $this->emitInitTest($objPtr, $h, $prop, $off, $gep, $out);
        if ($c === '') { return ''; }
        $lz = $this->ssa->allocLabel('lazyw.init');
        $ok = $this->ssa->allocLabel('lazyw.ok');
        $out .= '  br i1 ' . $c . ', label %' . $ok . ', label %' . $lz . "\n" . $lz . ":\n";
        $out .= $this->emitLazyInitCall($objPtr, $h->name);
        return $out . '  br label %' . $ok . "\n" . $ok . ":\n";
    }

    /** `Typed property C::$p must not be accessed before initialization` when
     *  `$prop` is still unset on `$objPtr`; '' when no check applies. */
    private function emitInitReadCheck(string $objPtr, ?ClassDef $h, string $prop, int $off, string $gep): string
    {
        if ($h === null || !$h->initChecked($prop)) { return ''; }
        $out = '';
        $c = $this->emitInitTest($objPtr, $h, $prop, $off, $gep, $out);
        if ($c === '') { return ''; }
        $u = $this->ssa->allocReg();
        $out .= '  ' . $u . ' = xor i1 ' . $c . ", true\n";
        $decl = $h->propertyMeta[$prop]->declaringClass ?? '';
        if ($decl === '') { $decl = $h->name; }
        $shown = isset($this->classes[$decl]) ? $this->classes[$decl]->display() : $decl;
        // An unset slot of a lazy ghost runs its initializer; still unset after that is php's Error.
        if ($this->lazyHolder($h)) {
            $lz = $this->ssa->allocLabel('lazy.init');
            $ok = $this->ssa->allocLabel('lazy.ok');
            $out .= '  br i1 ' . $u . ', label %' . $lz . ', label %' . $ok . "\n" . $lz . ":\n";
            $out .= $this->emitLazyInitCall($objPtr, $h->name);
            $c2 = $this->emitInitTest($objPtr, $h, $prop, $off, $gep, $out);
            $u2 = $this->ssa->allocReg();
            $out .= '  ' . $u2 . ' = xor i1 ' . $c2 . ", true\n";
            $out .= $this->emitThrowIf($u2, 'Error',
                'Typed property ' . \ltrim($shown, '\\') . '::$' . $prop . ' must not be accessed before initialization');
            return $out . '  br label %' . $ok . "\n" . $ok . ":\n";
        }
        return $out . $this->emitThrowIf($u, 'Error',
            'Typed property ' . \ltrim($shown, '\\') . '::$' . $prop . ' must not be accessed before initialization');
    }

    /** The class whose init-map facts govern `$objExpr->$prop`: the slot holder,
     *  else the receiver's static class (the map is one per class tree). */
    private function initMapHolder(Node $objExpr, string $prop): ?ClassDef
    {
        $h = $this->slotHolder($objExpr, $prop);
        if ($h !== null && $h->initMapOffset >= 0) { return $h; }
        $cls = $objExpr->type->class ?? '';
        if ($cls !== '' && isset($this->classes[$cls]) && $this->classes[$cls]->initMapOffset >= 0) {
            return $this->classes[$cls];
        }
        return $h;
    }

    /** Mark `$prop` initialized on `$objPtr` — every store to a tracked slot. */
    private function emitInitMark(string $objPtr, ?ClassDef $cd, string $prop, int $off, string $gep = ''): string
    {
        $out = '';
        $wm = $this->initMapWordOf($objPtr, $cd, $prop, $off, $gep, $out);
        if ($wm === null) { return ''; }
        $w = $this->ssa->allocReg();
        $w2 = $this->ssa->allocReg();
        return $out . '  ' . $w . ' = load i64, ptr ' . $wm[0] . "\n"
             . '  ' . $w2 . ' = or i64 ' . $w . ', ' . $wm[1] . "\n"
             . '  store i64 ' . $w2 . ', ptr ' . $wm[0] . "\n";
    }

    /** Mark `$prop` UNinitialized again — `unset($o->p)`. */
    private function emitInitClear(string $objPtr, ?ClassDef $cd, string $prop, int $off, string $gep = ''): string
    {
        $out = '';
        $wm = $this->initMapWordOf($objPtr, $cd, $prop, $off, $gep, $out);
        if ($wm === null) { return ''; }
        $nm = $this->ssa->allocReg();
        $w = $this->ssa->allocReg();
        $w2 = $this->ssa->allocReg();
        return $out . '  ' . $nm . ' = xor i64 ' . $wm[1] . ", -1\n"
             . '  ' . $w . ' = load i64, ptr ' . $wm[0] . "\n"
             . '  ' . $w2 . ' = and i64 ' . $w . ', ' . $nm . "\n"
             . '  store i64 ' . $w2 . ', ptr ' . $wm[0] . "\n";
    }

    /** An `i1` register: is `$prop` initialized on `$objPtr`? '' (no register)
     *  when the tree does not track it — the slot is always initialized. */
    private function emitInitTest(string $objPtr, ?ClassDef $cd, string $prop, int $off, string $gep, string &$out): string
    {
        $wm = $this->initMapWordOf($objPtr, $cd, $prop, $off, $gep, $out);
        if ($wm === null) { return ''; }
        $w = $this->ssa->allocReg();
        $a = $this->ssa->allocReg();
        $c = $this->ssa->allocReg();
        $out .= '  ' . $w . ' = load i64, ptr ' . $wm[0] . "\n"
              . '  ' . $a . ' = and i64 ' . $w . ', ' . $wm[1] . "\n"
              . '  ' . $c . ' = icmp ne i64 ' . $a . ", 0\n";
        return $c;
    }

    /**
     * The STATIC offset of `$prop` on `$objExpr`'s class, or null when no class
     * in the module puts it anywhere — i.e. when a static offset is a GUESS.
     *
     * The nullable form is the single source of truth; {@see propertyOffset}
     * is it plus the legacy slot-16 default. Callers that can do better on a
     * miss ask THIS one, so the "is a static offset knowable?" question and the
     * offset itself can never drift apart — the failure shape this audit has
     * paid for repeatedly (a guard and the thing it guards computed twice).
     */
    private function propertyOffsetOrNull(Node $objExpr, string $prop): ?int
    {
        $cls = $objExpr->type->class ?? '';
        if ($cls !== '' && isset($this->classes[$cls])) {
            $off = $this->classes[$cls]->propertyOffset($prop);
            if ($off >= 0) { return $off; }
            // `$prop` is declared only on a subclass: the static type
            // is a base class (e.g. `Stmt`) but the runtime object is
            // a subclass (`ClassStmt`) that adds `$prop`. Subclasses
            // prepend the parent's fields, so any subclass declaring
            // `$prop` carries it at a layout-consistent offset — borrow
            // it instead of falling through to the wrong slot 16 (which
            // would alias the base class's first property).
            $sub = $this->subclassPropOffset($cls, $prop);
            if ($sub >= 0) { return $sub; }
        }
        return null;
    }

    private function propertyOffset(Node $objExpr, string $prop): int
    {
        $off = $this->propertyOffsetOrNull($objExpr, $prop);
        return $off !== null ? $off : 16;
    }

    /**
     * Offset of `$prop` as declared by the subclasses of `$base`, or -1 when
     * none declares it, their slots disagree on representation
     * ({@see \Compile\Mir\Ownership::subclassPropHolder}), or they sit at
     * different offsets (`Call::$args` and `MethodCall::$args` are both
     * `Node[]`, one field apart). Resolves base-typed reads of a
     * subclass-only field (`$stmt->decl` where `$stmt: Stmt` but the object
     * is a `ClassStmt`).
     */
    private function subclassPropOffset(string $base, string $prop): int
    {
        if ($this->own->subclassPropHolder($base, $prop) === null) { return -1; }
        $off = -1;
        foreach ($this->classes as $cd) {
            if ($cd->name === $base || !$this->classExtends($cd->name, $base)) { continue; }
            $o = $cd->propertyOffset($prop);
            if ($o < 0) { continue; }
            if ($off >= 0 && $o !== $off) { return -1; }
            $off = $o;
        }
        return $off;
    }

    /**
     * The slot of `$prop` in `$objPtr` as a `ptr` in lastValue: the static
     * offset when there is one, else — a subclass-only field whose declarers
     * agree on representation but not on offset — the class_id dispatch over
     * the holders' own offsets ({@see emitPropAddrByClassIdPtr}). Either way the
     * slot keeps the representation {@see slotHolder} describes.
     */
    private function propSlotGep(Node $objExpr, string $objPtr, string $prop): string
    {
        $off = $this->propertyOffsetOrNull($objExpr, $prop);
        $gep = $this->ssa->allocReg();
        if ($off !== null) {
            $this->lastValue = $gep;
            $this->lastValueType = 'ptr';
            return '  ' . $gep . ' = getelementptr inbounds i8, ptr ' . $objPtr
                . ', i64 ' . (string)$off . "\n";
        }
        $out = $this->emitPropAddrByClassIdPtr($objPtr, $prop);
        $out .= '  ' . $gep . ' = inttoptr i64 ' . $this->lastValue . " to ptr\n";
        $this->lastValue = $gep;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** Whether `$prop` has a slot every consumer can treat by one declared
     *  type — statically placed, or placed per class but agreeing on repr. */
    private function propHasTypedSlot(Node $objExpr, string $prop): bool
    {
        return $this->propertyOffsetOrNull($objExpr, $prop) !== null
            || $this->slotHolder($objExpr, $prop) !== null;
    }

    /** The receiver's static class does not declare `$prop`: only its runtime class can say whether the slot exists. */
    private function classLacksProp(Node $objExpr, string $prop): bool
    {
        $cls = $objExpr->type->class ?? '';
        return $cls !== '' && isset($this->classes[$cls]) && !$this->isRebindableThis($objExpr)
            && $this->classes[$cls]->propertyOffset($prop) === -1;
    }

    /** A subclass declares `$prop`, the static class does not: an object of a class without the slot throws. */
    private function emitHolderGuard(string $objPtr, string $prop): string
    {
        $out = $this->emitLoadClassId($objPtr);
        $cid = $this->classIdReg;
        $ok = $this->ssa->allocLabel('holder.ok');
        $miss = $this->ssa->allocLabel('holder.miss');
        $out .= '  switch i64 ' . $cid . ', label %' . $miss . " [\n";
        foreach ($this->fixedPropertyHolders($prop) as $cd) { $out .= '    i64 ' . (string)$cd->classId . ', label %' . $ok . "\n"; }
        foreach ($this->magicPropHolders($prop, '__get') as $cn => $_) { $out .= '    i64 ' . (string)$this->classes[$cn]->classId . ', label %' . $ok . "\n"; }
        $out .= "  ]\n" . $miss . ":\n" . $this->emitUndefinedProp($objPtr, $prop) . '  br label %' . $ok . "\n" . $ok . ":\n";
        return $out;
    }

    /** Whether class `$name` transitively extends `$base`. */
    private function classExtends(string $name, string $base): bool { return $this->own->classExtends($name, $base); }
    /** @param array<int,string> $cases */
    private function emitAdaptiveClassIdBranch(string $cid, array $cases, string $default): string
    {
        // The ids nearly always arrive ascending (class-table order), so check
        // before sorting: a usort here — a PHP merge sort whose comparator reads
        // two erased arrays per step — was ~4 s of php-cs-fixer's EmitLlvm.
        /** @var int[] $ids */
        $ids = [];
        $ascending = true;
        $prev = \PHP_INT_MIN;
        foreach ($cases as $id => $_l) {
            $iv = (int)$id;
            if ($iv < $prev) { $ascending = false; }
            $prev = $iv;
            $ids[] = $iv;
        }
        if (!$ascending) { \sort($ids); }
        $pairs = [];
        foreach ($ids as $id) { $pairs[] = [$id, $cases[$id]]; }
        return $this->emitAdaptiveClassIdNode($cid, $pairs, $default);
    }

    /** @param array<int,array{0:int,1:string}> $pairs */
    private function emitAdaptiveClassIdNode(string $cid, array $pairs, string $default): string
    {
        $n = count($pairs);
        if ($n === 0) { return "  br label %" . $default . "\n"; }
        if ($n <= 4) {
            $out = '';
            foreach ($pairs as $i => $pair) {
                $cmp = $this->ssa->allocReg();
                $next = $i + 1 < $n ? $this->ssa->allocLabel('cid.next') : $default;
                $out .= '  ' . $cmp . ' = icmp eq i64 ' . $cid . ', ' . (string)$pair[0] . "\n";
                $out .= '  br i1 ' . $cmp . ', label %' . $pair[1] . ', label %' . $next . "\n";
                if ($i + 1 < $n) { $out .= $next . ":\n"; }
            }
            return $out;
        }
        $mid = intdiv($n, 2);
        $pivot = $pairs[$mid];
        $left = array_slice($pairs, 0, $mid);
        $right = array_slice($pairs, $mid + 1);
        $cmpEq = $this->ssa->allocReg();
        $cmpLt = $this->ssa->allocReg();
        $cmpLabel = $this->ssa->allocLabel('cid.cmp');
        $leftLabel = $this->ssa->allocLabel('cid.left');
        $rightLabel = $this->ssa->allocLabel('cid.right');
        return '  ' . $cmpEq . ' = icmp eq i64 ' . $cid . ', ' . (string)$pivot[0] . "\n"
            . '  br i1 ' . $cmpEq . ', label %' . $pivot[1] . ', label %' . $cmpLabel . "\n"
            . $cmpLabel . ":\n"
            . '  ' . $cmpLt . ' = icmp ult i64 ' . $cid . ', ' . (string)$pivot[0] . "\n"
            . '  br i1 ' . $cmpLt . ', label %' . $leftLabel . ', label %' . $rightLabel . "\n"
            . $leftLabel . ":\n" . $this->emitAdaptiveClassIdNode($cid, $left, $default)
            . $rightLabel . ":\n" . $this->emitAdaptiveClassIdNode($cid, $right, $default);
    }

}
