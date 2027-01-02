<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayLit;
use Compile\Mir\NullConst;
use Compile\Mir\StringConst;
use Compile\Mir\Walk;
use Compile\Mir\Spread_;
use Compile\Mir\Block;
use Compile\Mir\Call;
use Compile\Mir\Closure_;
use Compile\Mir\Invoke_;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Instanceof_;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Concat;
use Compile\Mir\Div;
use Compile\Mir\Echo_;
use Compile\Mir\FunctionDef;
use Compile\Mir\Foreach_;
use Compile\Mir\For_;
use Compile\Mir\DoWhile_;
use Compile\Mir\IncDec;
use Compile\Mir\StaticProp_;
use Compile\Mir\StoreStaticProp_;
use Compile\Mir\StaticLocalDecl_;
use Compile\Mir\Isset_;
use Compile\Mir\Unset_;
use Compile\Mir\ClassName_;
use Compile\Mir\RefAlias_;
use Compile\Mir\RefBind_;
use Compile\Mir\Throw_;
use Compile\Mir\TryCatch_;
use Compile\Mir\MirCatch;
use Compile\Mir\Ternary;
use Compile\Mir\Switch_;
use Compile\Mir\Break_;
use Compile\Mir\Continue_;
use Compile\Mir\Goto_;
use Compile\Mir\Label_;
use Compile\Mir\SwitchArm_;
use Compile\Mir\Match_;
use Compile\Mir\MatchArm_;
use Compile\Mir\If_;
use Compile\Mir\LoadLocal;
use Compile\Mir\MethodCall_;
use Compile\Mir\Mod;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\NewObj;
use Compile\Mir\RefCell_;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\Pass;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\Return_;
use Compile\Mir\StaticCall_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StoreProperty;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\While_;

/**
 * One inference method per MIR node kind.
 *
 * A trait on the one {@see InferTypes} host — split by concern so a reader opens
 * the file for the thing they are looking at. State stays on the host.
 */
trait InferNodes
{
    /**
     * Infer one function to a fixpoint over the loop-cell promotions. A local a
     * loop re-kinds is only discovered by inferring the loop (a call's return
     * kind is invisible to a pre-scan), and the promotion must hold from the
     * name's FIRST store — so the body is re-inferred with the name seeded as a
     * cell. Bounded: each round promotes at least one new name, and a promoted
     * name never demotes, so the set only grows.
     */
    private function inferFunction(FunctionDef $fn): void
    {
        $this->touchBody($fn->name);
        $this->inferFnBody = $fn->body;
        $this->collectSharedWordLocals($fn);
        $this->cellLoopLocals = [];
        $this->numLoopLocals = [];
        $this->tryStoreFrames = [];
        $this->floatLoopLocals = [];
        $this->nullLoopLocals = [];
        $this->elemLoopLocals = [];
        $rounds = 0;
        $recTries = 0;
        $startRet = $fn->returnType;
        $startSig = $this->sigs[$fn->name] ?? null;
        while (true) {
            $this->loopPromoGrew = false;
            $this->fnRecExcluded = false;
            $sig0 = $this->sigs[$fn->name] ?? null;
            $this->inferFunctionOnce($fn);
            if (\Compile\Stats::$on) {
                \Compile\Stats::bump('infer.fn_body_passes', 1);
            }
            if ($this->fnRecExcluded || $recTries > 0) {
                // A return that read a still-untyped call back into this function was left out of the union
                // ({@see inferReturn}): the signature the other returns gave holds only when a pass with those calls
                // typed by it ends on the same signature and a known union; else the old verdict, recursion merged.
                $sig1 = $this->sigs[$fn->name] ?? null;
                $u = $this->fnReturnUnion;
                $stable = $sig0 !== null && $sig1 !== null && $sig0->toString() === $sig1->toString()
                    && ($u === null ? $this->fnOtherReturns === 0 : $u->kind !== Type::KIND_UNKNOWN);
                if (!$stable || $this->fnRecExcluded && $recTries === 0) {
                    $recTries = $recTries + 1;
                    if ($recTries > 3) {
                        $this->recOff[$fn->name] = true;
                        $fn->returnType = $startRet;
                        if ($startSig !== null) { $this->sigs[$fn->name] = $startSig; } else { unset($this->sigs[$fn->name]); }
                        $recTries = 0;
                    }
                    continue;
                }
                $recTries = 0;
            }
            $rounds = $rounds + 1;
            if (!$this->loopPromoGrew || $rounds >= 4) {
                if (\Compile\Stats::$on) {
                    \Compile\Stats::bump('infer.fn_rounds.' . (string)$rounds, 1);
                }
                break;
            }
            $this->coercePromotedParams($fn);
        }
        $this->touchBody($fn->name);
    }

    /**
     * A promoted PARAM arrives RAW — the caller passed a concrete int/string, and
     * nothing in the body converts it before the first read. Prepend one
     * `$p = box($p)` (cell) / `$p = (float)$p` (widened numeric) at entry: the same
     * self-coercing store the if/else merge uses. Keyed per fn+param so the
     * module-level re-infers do not stack copies.
     */
    private function coercePromotedParams(FunctionDef $fn): void
    {
        foreach ($fn->params as $p) {
            $isCell = isset($this->cellLoopLocals[$p->name]);
            $isFloat = !$isCell && isset($this->floatLoopLocals[$p->name])
                && $p->type->kind === Type::KIND_INT;
            if (!$isCell && !$isFloat) { continue; }
            $key = $fn->name . '|' . $p->name;
            if (isset($this->cellLoopBoxedParams[$key])) { continue; }
            $this->cellLoopBoxedParams[$key] = true;
            $slot = $isCell ? Type::cell() : Type::float_();
            if (self::hasEntryCoercion($fn->body, $p->name, $slot)) { continue; }
            $stmts = [$this->boxBackStore($p->name, $p->type, $slot)];
            foreach ($fn->body->stmts as $s) { $stmts[] = $s; }
            $fn->body = new Block($stmts, Type::void());
        }
    }

    /** An earlier inference run (another instance) already prepended `$name = coerce($name)` into `$slot`. */
    private static function hasEntryCoercion(Block $body, string $name, Type $slot): bool
    {
        foreach ($body->stmts as $s) {
            if (!($s instanceof StoreLocal) || !($s->value instanceof LoadLocal) || $s->value->name !== $s->name
                || $s->declaredType === null) {
                return false;
            }
            if ($s->name === $name && $s->declaredType->kind === $slot->kind) { return true; }
        }
        return false;
    }

    private function isParamName(FunctionDef $fn, string $name): bool
    {
        foreach ($fn->params as $p) {
            if ($p->name === $name) { return true; }
        }
        return false;
    }

    /**
     * Whether every atom of a union is an object — the one union shape that
     * rides as a bare pointer. Any other mix (a string beside an array, an
     * object beside a string, a scalar beside anything) has no common machine
     * representation and travels NaN-boxed.
     */
    private function unionIsAllObj(Type $t): bool
    {
        $atoms = $t->atoms;
        if (\count($atoms) === 0) { return false; }
        foreach ($atoms as $a) {
            if ($a->kind !== Type::KIND_OBJ) { return false; }
        }
        return true;
    }

    /**
     * Locals a {@see \Compile\Mir\RefCell_} points at, in this body.
     *
     * Syntactic, so no fixpoint: unlike {@see InferScans::scanByRefElemWiden},
     * which has to chase what a CALLEE appends, "this body takes a storable
     * reference to this name" is visible where it is written.
     *
     * @param array<string, bool> $out
     */
    /** @param array<string,bool> $out */
    private function collectCellStaticLocals(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_STATIC_LOCAL_DECL) {
            $d = $n;
            if (!\str_starts_with($d->cell, '@g_')
                && isset($this->staticLocalTypes[$d->cell])
                && $this->staticLocalTypes[$d->cell]->kind === Type::KIND_CELL) {
                $out[$d->name] = true;
            }
            // A `global $g` whose scopes store more than one kind is a cell in
            // every scope ({@see InferScans::scanGlobalTypes}).
            if (\str_starts_with($d->cell, '@g_')
                && isset($this->globalVarTypes[$d->name])
                && $this->globalVarTypes[$d->name]->kind === Type::KIND_CELL) {
                $out[$d->name] = true;
            }
            return;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) { $this->collectCellStaticLocals($c, $out); }
    }

    /**
     * Locals `$x` of a `$x ??= v` whose read meets no store (typed unknown, or the cell this set made it) and whose
     * stores there put a scalar (int / float / bool; natively an array) the null start could not be told from.
     * @param array<string, bool> $out
     */
    private function collectCoalesceScalarLocals(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_NULLCOALESCE) {
            $l = $n->left;
            if ($l->kind === Node::KIND_LOAD_LOCAL && !isset($this->currentParamTypes[$l->name])
                && ($l->type->kind === Type::KIND_UNKNOWN || $l->type->kind === Type::KIND_CELL)
                && $this->storesScalar($n->right, $l->name)) {
                $out[$l->name] = true;
            }
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) { $this->collectCoalesceScalarLocals($c, $out); }
    }

    /** Does `$n` store an int / float / bool value into local `$name` (natively an array too: `[]` is the null buffer)? */
    private function storesScalar(Node $n, string $name): bool
    {
        if ($n->kind === Node::KIND_STORE_LOCAL && $n->name === $name) {
            $vt = $n->value->type;
            $vk = $vt->kind;
            if ($vk === Type::KIND_INT || $vk === Type::KIND_FLOAT || $vk === Type::KIND_BOOL) { return true; }
            if ($vt->isArray() && \Manticore\CompileArgs::$backend === 'native') { return true; }
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            if ($this->storesScalar($c, $name)) { return true; }
        }
        return false;
    }

    /**
     * @param array<string, bool> $out
     */
    private function collectRefCellLocals(Node $n, array &$out): void
    {
        // ⚠ Via Walk, never a narrowing helper: this file is a TRAIT, and there
        // the `as…(Node): RefCell_` idiom does not resolve the field offset —
        // see EmitLlvmLocals::preallocateLocals. Silent, too: the collector
        // simply found nothing, so the retype below never fired and `$a` stayed
        // `int`, which is exactly one wrong line in the witness.
        if ($n->kind === Node::KIND_REF_CELL) {
            $kids = \Compile\Mir\Walk::children($n);
            $lv = $kids[0];
            if ($lv->kind === Node::KIND_LOAD_LOCAL) { $out[$lv->name] = true; }
            return;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            $this->collectRefCellLocals($c, $out);
        }
    }

    /**
     * Seed a local array whose ELEMENT is a cell (mixed stores, a null element,
     * a cell-valued store, an element reference, a by-ref appending callee):
     * `vec[cell]` / `assoc[K, cell]` from its first read.
     *
     * Not a CELL PARAM slot (`array|string $x`, `mixed $x`): the caller boxed
     * that argument, so on every path no store takes the slot holds a tagged
     * word, and retyping it to an array read the tag as a buffer pointer —
     * `if (is_string($x)) { $x = [1, null]; } count($x)` folded is_string to
     * false and answered `-268435340`. The element-cell fact is about the ARRAY
     * the slot holds, which a cell slot already decodes by tag.
     */
    /**
     * `$r = &$a` makes two names ONE array: a store through either decides the
     * element channel of both, so the shape facts of an alias pair are pooled
     * ({@see scanAssocNode}). Left apart, `$r[] = null` cellified `$r` while
     * `$a` kept raw ints and read the stored null back as 0.
     */
    private function mergeAliasShapeFacts(): void
    {
        $n = \count($this->aliasTargets);
        for ($round = 0; $round <= $n; $round++) {
            $changed = false;
            for ($i = 0; $i < $n; $i++) {
                $a = $this->aliasTargets[$i];
                $b = $this->aliasSources[$i];
                for ($dir = 0; $dir < 2; $dir++) {
                    $from = $dir === 0 ? $a : $b;
                    $to = $dir === 0 ? $b : $a;
                    foreach ($this->assocValClasses[$from] ?? [] as $cls => $_) {
                        if (!isset($this->assocValClasses[$to][$cls])) {
                            $this->assocValClasses[$to][$cls] = true;
                            $changed = true;
                        }
                    }
                    if (isset($this->assocLocals[$from]) && !isset($this->assocLocals[$to])) { $this->assocLocals[$to] = true; $changed = true; }
                    if (isset($this->cellKeyLocals[$from]) && !isset($this->cellKeyLocals[$to])) { $this->cellKeyLocals[$to] = true; $changed = true; }
                    if (isset($this->intKeyLocals[$from]) && !isset($this->intKeyLocals[$to])) { $this->intKeyLocals[$to] = true; $changed = true; }
                    if (isset($this->strLitKeyLocals[$from]) && !isset($this->strLitKeyLocals[$to])) { $this->strLitKeyLocals[$to] = true; $changed = true; }
                    if (isset($this->recordDisqualified[$from]) && !isset($this->recordDisqualified[$to])) { $this->recordDisqualified[$to] = true; $changed = true; }
                }
            }
            if (!$changed) { break; }
        }
    }

    private function seedCellElemLocal(string $name): void
    {
        $pt = $this->currentParamTypes[$name] ?? null;
        if ($pt !== null && $pt->kind === Type::KIND_CELL) { return; }
        $this->cellElemLocals[$name] = true;
        if (isset($this->assocLocals[$name])) {
            $key = isset($this->cellKeyLocals[$name]) ? Type::cell() : Type::string_();
            $this->localTypes[$name] = Type::assoc($key, Type::cell());
        } else {
            $this->localTypes[$name] = Type::vec(Type::cell());
        }
    }

    private function inferFunctionOnce(FunctionDef $fn): void
    {
        $this->inClosureBody = \str_starts_with($fn->name, '__closure_');
        $this->inferFnName = $fn->name;
        // Only `__main` binds a `global $x` name implicitly (no decl node) — a
        // same-named local in any other scope is an ordinary local.
        $this->inMainBody = $fn->name === '__main';
        $this->resetJumpState();
        // The bisect handle — see Debug::$inferResetLocals.
        if (\Compile\Debug::$inferResetLocals !== []) {
            $rl = \Compile\Debug::$inferResetLocals;
            \Compile\Stats::bump("infer.reset_locals_hits", 1);
            $all = isset($rl['all']);
            if ($all || isset($rl['assocLocals'])) { $this->assocLocals = []; }
            if ($all || isset($rl['incStrLocals'])) { $this->incStrLocals = []; }
            if ($all || isset($rl['cellKeyLocals'])) { $this->cellKeyLocals = []; }
            if ($all || isset($rl['intKeyLocals'])) { $this->intKeyLocals = []; }
            if ($all || isset($rl['strLitKeyLocals'])) { $this->strLitKeyLocals = []; }
            if ($all || isset($rl['cellElemLocals'])) { $this->cellElemLocals = []; }
            if ($all || isset($rl['emptyArrValLocals'])) { $this->emptyArrValLocals = []; }
            if ($all || isset($rl['nestedScalarStoreLocals'])) { $this->nestedScalarStoreLocals = []; }
            if ($all || isset($rl['nestedCellVecLocals'])) { $this->nestedCellVecLocals = []; }
            if ($all || isset($rl['recordLitLocals'])) { $this->recordLitLocals = []; }
            if ($all || isset($rl['recordDisqualified'])) { $this->recordDisqualified = []; }
            if ($all || isset($rl['recordLocals'])) { $this->recordLocals = []; }
            if ($all || isset($rl['floatLocals'])) { $this->floatLocals = []; }
            if ($all || isset($rl['cellMergeLocals'])) { $this->cellMergeLocals = []; }
            if ($all || isset($rl['arithUsedLocals'])) { $this->arithUsedLocals = []; }
            if ($all || isset($rl['cellCaptureLocals'])) { $this->cellCaptureLocals = []; }
            if ($all || isset($rl['localBuiltArrays'])) { $this->localBuiltArrays = []; }
            if ($all || isset($rl['refPinnedLocals'])) { $this->refPinnedLocals = []; }
        }
        $this->localTypes = [];
        $this->refHeldType = [];
        $this->refHeldMsg = [];
        $this->refBoundCell = [];
        $this->narrowSlots = [];
        $this->kindAliasOf = [];
        $this->currentParamTypes = []; $this->arrayHintedParamNames = []; $this->currentByRefParams = [];
        // Computed BEFORE the walk, not after it: a store re-derives its local's
        // type as it is visited, so a force applied at the end of the pass is
        // undone by `$a = 1` on the next round and the fixpoint never carries it.
        // The two readers below consult this set directly.
        $this->refCellLocalsCur = [];
        if ($this->bodyHas($fn, Node::KIND_REF_CELL)) {
            $this->collectRefCellLocals($fn->body, $this->refCellLocalsCur);
        }
        // A `static $x;` whose stores are scalar rides a CELL for the same
        // reason a ref-taken slot does: its null start must stay observable
        // ({@see InferScans::scanStaticLocalTypes}), so every store boxes. A
        // reference alias of such a slot (`$t = &$g`) is the same slot.
        if ($this->bodyHas($fn, Node::KIND_STATIC_LOCAL_DECL)) {
            $this->collectCellStaticLocals($fn->body, $this->refCellLocalsCur);
        }
        // `$show ??= $opt ?? false` on a name no store reaches first (a loop's first pass): the slot holds null
        // there and the scalar later, which only a cell tells apart (a raw `false` read as null re-ran the default)
        if ($this->bodyHas($fn, Node::KIND_NULLCOALESCE)) {
            $this->collectCoalesceScalarLocals($fn->body, $this->refCellLocalsCur);
        }
        if ($this->bodyHas($fn, Node::KIND_REF_ALIAS)) {
            foreach (\Compile\Mir\LocalSlots::aliasBoxNames($fn, \array_keys($this->mainGlobalNames)) as $an => $_) {
                $this->refCellLocalsCur[$an] = true;
            }
        }
        $this->refCellLocalsCur =\Compile\Mir\LocalSlots::closeRefCellsOverAliases($fn->body, $this->refCellLocalsCur);
        // A local bound to an element's reference BOX (`$r = &$a[$k]` on a cell
        // channel, {@see EmitLlvmObjects::emitRefAddr}) reads and writes that
        // box — a cell — whatever it is later assigned.
        if ($this->bodyHas($fn, Node::KIND_REF_ADDR)) { $this->collectElemRefTargetsInfer($fn->body); }
        foreach ($fn->params as $p) {
            // A MIXED-REPRESENTATION union param (`string|array`, `object|string`)
            // arrives NaN-BOXED — the call site emits __manticore_box_array /
            // box_ptr for it, because no single machine representation covers the
            // atoms. The slot is therefore a CELL and every read has to unbox by
            // tag. Left typed KIND_UNION the readers took the all-object path
            // (EmitLlvmMemory: "a union value is a bare object pointer") and
            // inttoptr'd the tag bits: `count($m)` on a `string|array` param
            // SIGSEGV'd, `implode()` produced nothing, and a raw `$m = [$m]` store
            // left the slot sometimes-cell / sometimes-raw. An ALL-OBJECT union
            // (`A|B`) genuinely is a bare pointer and keeps its union type — the
            // virtual-dispatch path reads its atoms.
            $pt = $p->type;
            if ($pt->kind === Type::KIND_UNION && !$this->unionIsAllObj($pt)) {
                $pt = Type::cell();
            }
            $this->localTypes[$p->name] = $pt;
            $this->currentParamTypes[$p->name] = $pt; if ($p->arrayHinted && !$p->byRef) { $this->arrayHintedParamNames[$p->name] = true; }
            if ($p->byRef) { $this->currentByRefParams[$p->name] = true; }
        }
        // Closure body: seed its capture params (the first N) with the value
        // types observed at the capture site (recorded in pass 1). Safe — this
        // is the fn's own fresh localTypes (no snapshot held), not a restore.
        $clNode = $this->closureNodeByName[$fn->name] ?? null;
        if ($clNode !== null) {
            $ci = 0;
            foreach ($clNode->captures as $c) {
                $pn = $this->paramNameAt($fn, $ci);
                if ($pn !== '' && $c->type->kind !== Type::KIND_UNKNOWN) {
                    $this->localTypes[$pn] = $c->type;
                }
                $ci = $ci + 1;
            }
        }
        // …and undo that seeding where the two frames were PROVEN to disagree.
        // A by-ref capture is one shared word, so the capture-site type is only a
        // hypothesis about it; when the body stores another kind the slot is a
        // CELL on both sides. Applied AFTER the loop above on purpose — it is the
        // correction to it. {@see InferScans::scanByRefCaptureWiden}
        $this->cellCaptureLocals = $this->byRefCaptureCellLocals[$fn->name] ?? [];
        foreach ($this->cellCaptureLocals as $name => $unused) {
            // A by-value PARAM still arrives in its declared representation;
            // its slot turns cell at the entry store {@see boxParamAtEntry} plants.
            if ($this->paramArrivesRaw($fn, $name)) { continue; }
            $this->localTypes[$name] = Type::cell();
            // The closure's by-ref capture PARAM is that word too: an erased
            // one left the emitter storing a raw string into the cell the
            // capturing frame reads (`use (&$i)` over a retyped `int &$i`).
            foreach ($fn->params as $cp) {
                if ($cp->name === $name && $cp->byRef && $cp->type->kind === Type::KIND_UNKNOWN) {
                    $cp->type = Type::cell();
                }
            }
        }
        // Pre-scan: refine a bare `array $p` param to vec[string] when the
        // body uses its elements as strings (`$x=$p[$i]; $x==="..."` / `$x[0]`
        // / substr($x)). Without an element type `$p[$i]` is i64 and a string
        // subscript / `===` mis-compiles (vec-access reads string bytes as an
        // index → SIGSEGV). Self-host needs this for the argv/options chain.
        $this->scanParamElements($fn);
        // Pre-scan: promote an array/unknown param to cell when it's stored into
        // a `mixed` property, so the call site boxes the (typed) argument.
        $this->scanParamCellSinks($fn);
        // Pre-scan: a local that is ever string-keyed (`$m["k"] = v`) is an
        // assoc, even when it starts life as an empty `[]` (which would
        // otherwise infer vec[unknown] and emit a vec-layout buffer — a
        // string-key store on that buffer reads the key as an i64 index and
        // faults). Seeing the shape up front lets the empty literal allocate
        // an assoc buffer.
        $this->assocLocals = [];
        $this->cellKeyLocals = [];
        $this->intKeyLocals = [];
        $this->strLitKeyLocals = [];
        $this->cellElemLocals = [];
        $this->assocValClasses = [];
        $this->aliasTargets = [];
        $this->aliasSources = [];
        $this->byRefFeBind = [];
        $this->emptyArrValLocals = [];
        $this->nestedScalarStoreLocals = [];
        $this->nestedCellVecLocals = [];
        $this->recordLitLocals = [];
        $this->recordDisqualified = [];
        $this->recordLocals = [];
        // A string local that is `++`'d rides a cell (numeric→int/float, else the
        // Perl-incremented string). Detect: the local is BOTH an IncDec target and
        // assigned a string-producing value (literal / concat).
        $this->incStrLocals = [];
        // Float-slot pre-pass: a local that ever receives a float-producing value
        // is seeded FLOAT further down, so the body infers it float throughout — a
        // loop accumulator (`$s = 0; for(...) { $s += 1.5; }`) keeps the float
        // type the back-edge merge would otherwise erase (int ∪ float → unknown).
        // Collected HERE rather than at its seeding site: the predicate is purely
        // syntactic, so the only thing that pinned it later was the walk it rode.
        $this->floatLocals = [];
        $incTargets = [];
        $strAssigned = [];
        // ONE walk for all three shape scans ({@see InferScans::scanLocalShapes}).
        $this->scanLocalShapes($fn->body, $incTargets, $strAssigned);
        $this->mergeAliasShapeFacts();
        foreach ($incTargets as $name => $unused) {
            if (isset($strAssigned[$name])) { $this->incStrLocals[$name] = true; }
        }
        // A MIXED-key array — string-keyed ($m["a"]=…) AND int-keyed ($m[5]=…) —
        // must ride a tagged cell key end-to-end (key_cell_at boxes each entry by
        // its KIND), else foreach reads the int key as a string ptr → SIGSEGV.
        foreach ($this->intKeyLocals as $name => $unused) {
            if (isset($this->strLitKeyLocals[$name])) { $this->cellKeyLocals[$name] = true; }
        }
        // A record local = a candidate (all-string-key literal) never disqualified
        // (never element-mutated, never assigned a non-record value). Its type
        // keeps the {@see Type::record} shape (set by inferStoreLocal) — same assoc
        // repr, plus per-field types for a shape-aware consumer.
        foreach ($this->recordLitLocals as $name => $unused) {
            if (!isset($this->recordDisqualified[$name])) { $this->recordLocals[$name] = true; }
        }
        // A local whose element stores carry ≥2 distinct value kinds is a mixed
        // array: seed a CELL element up front so EVERY load/store sees it (a
        // single forward pass would leave the early stores typed by the
        // unrefined scalar element → stored raw → read back as garbage).
        foreach ($this->assocValClasses as $name => $classes) {
            // A by-value typed array PARAM holds its callers' elements as well:
            // `$a[] = 's'` into a `vec[int]` param is mixed with one store (the
            // entry store converts it, {@see cellElemParamEntry}).
            $pc = $this->byValueParamElemClass($fn, $name);
            if ($pc !== '') { $classes[$pc] = true; }
            // A `null` element is special: its raw repr (0) differs from its cell
            // repr (box_null), so even a HOMOGENEOUS-null local ($d[]=null only)
            // must ride a cell element — else the store writes raw 0 and a later
            // isset/`??`/read misdecodes it as float(0) (every other single kind
            // has raw==boxed and reconciles). So a lone `null` also forces a cell.
            if (\count($classes) < 2 && !isset($classes['null'])) { continue; }
            if (isset($this->recordLocals[$name])) { continue; } // record keeps its shape
            // A SHAPED param/local (declared or `@var`-bound) legitimately holds
            // different kinds at different fields — that disagreement is the
            // shape, not a mixed array. Demoting it here would run BEFORE
            // inferStoreElement ever sees the store and would throw the fields
            // away for the WHOLE function, defeating {@see inferStoreElement}'s
            // constant-key preservation.
            if (($this->localTypes[$name] ?? null)?->isShape()) { continue; }
            $this->seedCellElemLocal($name);
        }
        // A store of an already-CELL value into a local array makes its element a
        // cell — one store is enough, and the pre-inference coarseValueClass scan
        // above can't see it (the value is a variable read). scanLocalElemFromStores
        // finds these after a first pass and seeds them here, so the re-infer types
        // every read of the local as the cell it really holds.
        foreach ($this->forcedCellElemLocals[$fn->name] ?? [] as $name => $unused) {
            if (isset($this->recordLocals[$name])) { continue; }
            $this->seedCellElemLocal($name);
        }
        // A local handed BY-REF to a callee that APPENDS a foreign element
        // ({@see scanByRefElemWiden}). Unlike the store-driven force above this
        // one overrides a RECORD: `$b = ['a' => 1]` is an untouched all-string-key
        // literal HERE, so the record shape survives — but the callee is about to
        // write `$b['note'] = 'hi'` through the by-ref param, and the record's
        // per-field int slot has no room for the string. A record is a shape
        // claim about the WHOLE local, and a by-ref callee is part of that whole.
        // The root local of an element reference (`$r = &$c[$k]`, `&$c[]`,
        // `&$l['k'][$j]`): the element is promoted into a reference BOX, and the
        // slot then holds cell(REF, box) — a cell channel whatever the other
        // stores say. Typed from the appends alone, `$c[0]` read the REF cell as
        // a raw string pointer.
        $this->refElemBases = [];
        if ($this->hasRefStoredElems || $this->bodyHas($fn, Node::KIND_REF_ADDR) || $this->bodyHas($fn, Node::KIND_REF_CELL)) {
            $this->collectRefElemBases($fn->body);
            // `$e = &$t; $e = &$e[$k];`: the element is promoted in the array every alias shares
            $grew = $this->refElemBases !== [];
            while ($grew) {
                $grew = false;
                foreach ($this->aliasTargets as $i => $at) {
                    $as = $this->aliasSources[$i];
                    if (isset($this->refElemBases[$at]) !== isset($this->refElemBases[$as])) {
                        $this->refElemBases[$at] = true;
                        $this->refElemBases[$as] = true;
                        $grew = true;
                    }
                }
            }
        }
        foreach ($this->refElemBases as $name => $unused) {
            unset($this->recordLocals[$name]);
            if (isset($this->recordLitLocals[$name])) { $this->assocLocals[$name] = true; }
            $this->seedCellElemLocal($name);
        }
        foreach ($this->byRefCellElemLocals[$fn->name] ?? [] as $name => $unused) {
            unset($this->recordLocals[$name]);
            // A record literal is string-keyed by definition; once it stops being
            // a record it is a plain ASSOC. Say so, because the literal-binding
            // retype ({@see inferStoreLocal}) reads assocLocals for the container
            // shape — without this `['a'=>1]` re-emerges as a vec[cell] and the
            // string key lands under a positional index.
            if (isset($this->recordLitLocals[$name])) { $this->assocLocals[$name] = true; }
            $this->seedCellElemLocal($name);
        }
        $this->cellElemParamEntry($fn);
        // A local a `&` points at from a STORING position is a CELL for its whole
        // lifetime — the tree's one-slot-one-representation rule, applied to the
        // one construct that can hand a slot to a holder that reads it by TAG.
        //
        // Measured, not assumed: with the slot left `int`, `$a = 1; $refs = [&$a];
        // echo $refs[0];` printed 4.94E-324 — the bit pattern of 1, read as a
        // double, because the box held a RAW word while the array element decoded
        // by tag. That is the epic's own disease (a value crossing a cell channel
        // without being self-describing), and like every other instance of it the
        // fix belongs at the PRODUCER. Retyping here makes `$a = 1` NaN-box
        // through machinery that already exists, and every reader of `$a` — the
        // reference's or its own — then agrees.
        foreach ($this->refCellLocalsCur as $name => $unused) {
            $this->localTypes[$name] = Type::cell();
        }
        // Nested-subscript mixed array: a local whose element is an inner array
        // built from an empty `[]` (→ vec[unknown]) that then receives a nested
        // SCALAR store (`$a[k][…] = "v"`) — the scalar would be written raw into
        // the untyped inner vec and read back as garbage. Promote the local's
        // VALUE element to vec[cell] so the inner store/read box. The empty-literal
        // gate excludes matmul (`$m[0]=[1,2]` — non-empty inner, concrete element).
        foreach ($this->emptyArrValLocals as $name => $unused) {
            if (!isset($this->nestedScalarStoreLocals[$name])) { continue; }
            // A local that ALSO holds a scalar sibling (`$r["x"]="s"` next to
            // `$r["arr"][]=…`) is heterogeneous — the ≥2-value-kind pass above
            // already seeded its element as a plain CELL (scalar OR inner-array-
            // as-cell). vec[cell] here assumes EVERY element is an inner array;
            // that demotes the correct cell and the scalar sibling then stores
            // raw / the nested read `cow_cell`s a raw ptr → SIGSEGV. The nested
            // append works fine on a plain-cell element (the group idiom proves
            // it), so leave a heterogeneous local as cell.
            if (isset($this->cellElemLocals[$name])) { continue; }
            // A PARAM arrives with the caller's element representation (cells, or raw inner
            // arrays of other shapes): only a cell element holds every arrival.
            if ($this->isParamName($fn, $name)) { $this->seedCellElemLocal($name); continue; }
            $this->nestedCellVecLocals[$name] = true;
            $val = Type::vec(Type::cell());
            if (isset($this->assocLocals[$name])) {
                $key = isset($this->cellKeyLocals[$name]) ? Type::cell() : Type::string_();
                $this->localTypes[$name] = Type::assoc($key, $val);
            } else {
                $this->localTypes[$name] = Type::vec($val);
            }
        }
        // Seed the float slots collected by the shape scan above. An array local
        // (assoc) is never a float slot.
        // A loop-widened numeric (found by inferring a PREVIOUS round — a plain
        // `$f = 2.5` in the body, which the syntactic scan above deliberately
        // ignores) joins the float slots, so its pre-loop int store sitofp's.
        foreach ($this->floatLoopLocals as $fll => $unused) {
            $this->floatLocals[$fll] = true;
        }
        foreach ($this->floatLocals as $fln => $unused) {
            if (isset($this->assocLocals[$fln])) { continue; }
            // A loop-widened PARAM arrives raw int — its slot only becomes float
            // after the entry sitofp store, exactly as for a cell-promoted one.
            if (isset($this->floatLoopLocals[$fln]) && $this->isParamName($fn, $fln)) { continue; }
            // A CELL param's slot is a cell on every path — a `mixed &$v` the
            // body writes `$v = (float)$v` on ONE branch (settype) is still a
            // cell at entry; seeding it float made the first read unbox a
            // string as a double.
            $cpt = $this->currentParamTypes[$fln] ?? null;
            if ($cpt !== null && $cpt->kind === Type::KIND_CELL) { continue; }
            $this->localTypes[$fln] = Type::float_();
        }
        $this->genValueType = null;
        $this->genKeyType = null;
        $this->fnReturnUnion = null;
        $this->fnSelfReturns = 0;
        $this->fnOtherReturns = 0;
        $this->fnBareReturn = false;
        $this->cellMergeLocals = [];
        $this->globalBackedNames = [];
        $this->globalCellBound = [];
        $this->arithUsedLocals = [];
        $this->refPinnedLocals = [];
        // ONE walk for the late facts — arith-used, by-ref-pinned, and which
        // arrays this function builds from `[]` (the soundness gate on the
        // elemLoopLocals pin below). {@see InferScans::scanLocalFacts}.
        $this->scanLocalFacts($fn->body);
        $this->emptyLitNest = $this->emptyLitNesting();
        // LAST, so it wins over every seeding scan above (a float/assoc seed would
        // otherwise pin a slot the loop already proved polymorphic): a name a loop
        // re-kinds is a cell from function ENTRY — its reads dispatch by tag
        // everywhere, not merely after the loop. {@see loopMerge}
        //
        // A PARAM is the exception: it arrives raw, so its slot is only a cell
        // AFTER the entry box-back store ({@see coercePromotedParams}). Seeding it
        // cell here would type that store's own `box($p)` operand as an
        // already-boxed cell — the store would copy the raw bits through and the
        // first read would unbox garbage.
        foreach ($this->cellLoopLocals as $cln => $unused) {
            if ($this->isParamName($fn, $cln)) { continue; }
            $this->localTypes[$cln] = isset($this->numLoopLocals[$cln]) ? Type::numericCell(Type::NUM_INT | Type::NUM_FLOAT) : Type::cell();
        }
        // Same discipline for a `null`-seeded accumulator a loop assigns an
        // object ({@see loopMerge}): the name is that object type from ENTRY, so
        // the body's `$acc === null` compares a pointer to 0 instead of folding
        // to a constant TRUE. A param is excluded for the same reason as above —
        // it arrives raw, and a `?C` param is already typed by its hint.
        foreach ($this->nullLoopLocals as $nln => $nty) {
            if ($this->isParamName($fn, $nln)) { continue; }
            $this->localTypes[$nln] = $nty;
        }
        // Same discipline for an array whose ELEMENT only the loop body proves
        // ({@see loopMerge}): `$out = []` seeds the element unknown, so an index
        // read inside that loop decodes the erased channel unless the name carries
        // the merged array type from ENTRY. The `[]` store itself then builds an
        // array of the right element shape, which is the point — an empty array
        // has no element for the re-type to contradict.
        foreach ($this->elemLoopLocals as $eln => $ety) {
            if ($this->isParamName($fn, $eln)) { continue; }
            $this->localTypes[$eln] = $ety;
        }
        // A param default is emitted at a call site that omits the argument
        // (a closure pad, a method-call pad) and boxed by its type there, so
        // it has to carry one: untyped, `[1, 2]` crossed into an erased param
        // as a raw array its elements were never cellified for.
        foreach ($fn->params as $p) {
            if ($p->default !== null) { $this->inferNode($p->default); }
        }
        $this->inferNode($fn->body);
        // A function returning a CLOSURE loses the concrete `obj<__closure_N>`
        // class otherwise — an undeclared return is `unknown`, a declared
        // `: \Closure` is the generic KIND_CLOSURE — so `$g = make(); $g()`
        // dynamic-dispatches and (for a generator closure) `foreach` can't find
        // the Generator sig. Narrow: when every return is the SAME closure
        // class, adopt it as the sig. Multi-closure returns union to unknown
        // (no `__closure_` class) and keep the declared type.
        // The DECLARED kind, not the current one. Every adoption below reads it
        // as "the source said nothing useful here" — but `$fn->returnType` is
        // rewritten in place, so after one pass adopts, the next pass sees the
        // adopted kind and the guard shuts the door. That is wrong the moment
        // the BODY changes underneath: Monomorphize specializes `array_sum`'s
        // param to vec[float] IN PLACE, its `int|float` had already been
        // narrowed to `int` for the erased body, and the float body then sat
        // behind an `-> int` signature (`echo array_sum([0.1,0.2,0.3])` → 0).
        // Re-deriving from the declaration every pass converges on the same
        // value when nothing changed, and follows the body when it does.
        $rk = ($this->declaredReturns[$fn->name] ?? $fn->returnType)->kind;
        $u = $this->fnReturnUnion;
        if ((\Compile\Native\NativeLib::$building || $fn->lsbFamily) && $u !== null && $u->class !== null && \str_starts_with($u->class, '__closure_')
            && !\str_starts_with($fn->name, '__closure_')) {
            // (which closure a native library's function, or a late-bound method, returns is not its callers' to know)
            $u = Type::closure();
        }
        if (($rk === Type::KIND_UNKNOWN || $rk === Type::KIND_CLOSURE) && $u !== null
            && $u->class !== null && \str_starts_with($u->class, '__closure_')) {
            $fn->returnType = $u;
            $this->sigs[$fn->name] = $u;
        }
        // Every value return is a call back into this function: it yields a value only if some call does, and none
        // does — a mixed cell carries whatever a caller (a virtual override, a throw) hands back.
        if ($rk === Type::KIND_UNKNOWN && $this->fnSelfReturns > 0 && $this->fnOtherReturns === 0 && !$fn->isGenerator) {
            $fn->returnType = Type::cell();
            $this->sigs[$fn->name] = $fn->returnType;
        }
        // An untyped return that actually yields a cell (e.g. `return $mixed`)
        // is `mixed` — adopt cell so the CALL expression is typed cell (callers
        // then unbox/dispatch by tag instead of reading the raw boxed bits, e.g.
        // `f() && g()` truthiness). Narrow only when the body truly returns a
        // cell (minimal cascade).
        if ($rk === Type::KIND_UNKNOWN && $u !== null && $u->kind === Type::KIND_CELL) {
            $fn->returnType = $u;
            $this->sigs[$fn->name] = $u;
        }
        // An untyped function whose every return agrees on ONE scalar kind
        // (`function f($x){ return "v=".$x; }` → string) otherwise keeps an
        // `unknown` sig, so the CALL expression is unknown and `echo f()` renders
        // the string ptr as a number (%d). Adopt the concrete scalar so callers
        // type the result. Scalars only — array/obj carry rc and are handled by
        // NarrowReturns / their own discipline; a mixed-path return already
        // collapsed to unknown (unionWith) above and is not adopted.
        if ($rk === Type::KIND_UNKNOWN && $u !== null
            && ($u->kind === Type::KIND_STRING || $u->kind === Type::KIND_INT
                || $u->kind === Type::KIND_FLOAT || $u->kind === Type::KIND_BOOL
                || $u->kind === Type::KIND_NULL)) {
            // A path that falls off the end (or a bare `return;`) yields NULL, which
            // no raw scalar can carry: the result is a tagged cell.
            $nullPath = !$fn->isGenerator && ($this->fnBareReturn || !$this->alwaysExits($fn->body));
            $adopt = $nullPath && $u->kind !== Type::KIND_NULL ? Type::cell() : $u;
            $fn->returnType = $adopt;
            $this->sigs[$fn->name] = $adopt;
        }
        // An un-hinted factory whose every return is the SAME concrete object
        // class (`static function create() { return new static(); }`) keeps an
        // unknown sig otherwise, so a chained `create()->method()` reads the
        // result as a raw pointer. Narrow to that object type.
        if ($rk === Type::KIND_UNKNOWN && $u !== null
            && (($u->kind === Type::KIND_OBJ && $u->class !== null) || $u->kind === Type::KIND_CLOSURE)) {
            $fn->returnType = $u;
            $this->sigs[$fn->name] = $u;
        }
        // A cell-KEYED assoc return (dynamic int-or-string keys, e.g. a rebuild
        // `$o[$k] = …` over an erased foreach) must reach the caller typed so a
        // `foreach ($r as $k => $v)` uses the tagged-key path (key_cell_at) and
        // preserves string AND int keys. NarrowReturns runs only AFTER InferTypes,
        // so without adopting it here the caller types the result vec/unknown and
        // reads a string-key pointer as a raw int. Narrow only this dynamic-key
        // assoc shape (other array returns stay with NarrowReturns).
        if ($rk === Type::KIND_UNKNOWN && $u !== null
            && $u->isAssoc() && $u->key !== null && $u->key->kind === Type::KIND_CELL) {
            $fn->returnType = $u;
            $this->sigs[$fn->name] = $u;
        }
        // A fused `array_map` loop ({@see InlineClosures::fuseMap}) is declared with an
        // unknown return, and its body types only once its callback parameter does: a
        // call that consumes the result must see the concrete array HERE, before
        // Monomorphize keys a specialisation on its argument types. Left to the full
        // NarrowReturns, the consumer stayed on its body-guessed `vec[string]` and was
        // then handed a `vec[int]` it reads as string pointers. The result keeps the
        // input's keys, so the type is built from the input's key kind, never from the
        // untyped store loop's own `vec`.
        if ($rk === Type::KIND_UNKNOWN && $u !== null && \str_starts_with($fn->name, '__mc_fuse_map_')
            && $u->isArray() && $u->element !== null
            && $u->element->kind !== Type::KIND_UNKNOWN && $u->element->kind !== Type::KIND_CELL
            && $fn->params[0]->type->isArray()) {
            $in = $fn->params[0]->type;
            $rt = null;
            if ($u->key !== null) {
                // The key the store loop BUILDS wins: a foreach over a list of cells or
                // over a string-keyed array binds its key as a cell (a hashed buffer;
                // php turns a numeric-string key into an int), so `$o[$k] = …` builds a
                // cell-keyed result. NarrowReturns keys the return from the same body;
                // typing it from the input instead re-typed it against NarrowReturns
                // every sweep, one "narrowed" function per round up to the round cap
                // (symfony-app: ~12k rounds, 18 minutes).
                $rt = Type::assoc($u->key, $u->element);
            } elseif (!$in->isAssoc() && !$in->hasShape()) {
                $rt = Type::vec($u->element);
            } elseif ($in->key !== null && ($in->key->kind === Type::KIND_STRING || $in->key->kind === Type::KIND_INT)) {
                $rt = Type::assoc($in->key, $u->element);
            }
            if ($rt !== null) {
                $fn->returnType = $rt;
                $this->sigs[$fn->name] = $rt;
            }
        }
        // A CLOSURE always boxes a scalar return to a tagged cell (uniform ABI,
        // {@see EmitLlvm::emitReturn}). A return still UNKNOWN after the above
        // narrowings is integer arithmetic on cell params (`fn($x) => $x * 2`):
        // type it CELL so a DIRECT `$dbl(21)` call reads the boxed result by tag
        // (echo / store / compare), matching the dynamic `callable` path
        // ({@see inferInvoke}, which already types that result cell). Closures
        // only — a named fn's unknown keeps the integer-raw convention the
        // self-build relies on.
        if ($fn->returnType->kind === Type::KIND_UNKNOWN
            && \str_starts_with($fn->name, '__closure_')) {
            $fn->returnType = Type::cell();
            $this->sigs[$fn->name] = Type::cell();
        }
        // A declared CELL return whose body agrees on ONE concrete numeric kind
        // — `int|float`'s array_sum float specialization, and equally a `mixed`
        // that only ever returns float — narrows to that scalar so `return $sum`
        // does NOT box the value (box_float truncates the mantissa → 0.6 →
        // 0.5999…), and so `f() - g()` subtracts DOUBLES instead of unboxing two
        // NaN-boxed payloads as ints (which yields int(0), not float).
        //
        // Not restricted to a NUMERIC cell: a plain `mixed` is the same KIND_CELL
        // and the `$u` guard below does the real work — an all-int or all-float
        // body is exactly as narrowable either way. Anything genuinely mixed
        // (int+float, or a null arm) collapses `$u` to a cell/unknown above and
        // is not adopted, so `?int` and a real `mixed` still stay cells.
        //
        // EXCEPT an erased generics thunk (`Spec__m$erased`): its cell return is
        // a FIXED ABI — the dispatch switch calls it FOR an erased receiver and
        // unboxes the result as a cell. Its body is `return $spec->m(…)`, a raw
        // int/float from the specialized method, so `$u` looks narrowable — but
        // narrowing makes it return that raw value, and the erased caller then
        // unboxes a raw 2^50 as a cell → 0 (MEASURED: generics_reified). The
        // suffix is LowerReify's stable reification marker.
        if ($rk === Type::KIND_CELL && $u !== null
            && !\str_contains($fn->name, '$erased')
            // (nor an adapter a native library calls: the library was compiled for the declared result)
            && !\Compile\Native\NativeLib::declared($fn->name)
            && ($u->kind === Type::KIND_INT || $u->kind === Type::KIND_FLOAT)) {
            $fn->returnType = $u;
            $this->sigs[$fn->name] = $u;
        }
        // A generator's value element = union of its yield value types (and key
        // type); refine the returnType (and the cached sig) so foreach/callers
        // see Generator<TKey, TValue>.
        if ($fn->isGenerator) {
            // Prefer the inferred types; fall back to a declared
            // `Generator<K, V>` when the body yields nothing concrete.
            $dv = $fn->returnType->isGenerator() ? $fn->returnType->element : null;
            $dk = $fn->returnType->isGenerator() ? $fn->returnType->key : null;
            $vt = $this->genValueType ?? $dv ?? Type::unknown();
            $kt = $this->genKeyType ?? $dk;
            $fn->returnType = Type::generator($vt, $kt);
            $this->sigs[$fn->name] = $fn->returnType;
        }
    }

    private function inferNode(Node $node): Type
    {
        $kind = $node->kind;
        if ($kind === Node::KIND_INT_CONST
            || $kind === Node::KIND_FLOAT_CONST
            || $kind === Node::KIND_STRING_CONST
            || $kind === Node::KIND_BOOL_CONST
            || $kind === Node::KIND_NULL_CONST) {
            return $node->type;
        }
        if ($kind === Node::KIND_LOAD_LOCAL)  { return $this->inferLoadLocal($node); }
        if ($kind === Node::KIND_STORE_LOCAL) {
            $st = $this->inferStoreLocal($node);
            if (\count($this->tryStoreFrames) > 0) { $this->noteTryStore($node->name); }
            return $st;
        }
        // Hottest kinds first: the arms are mutually exclusive and each test is a string compare.
        if ($kind === Node::KIND_METHOD_CALL)     { return $this->inferMethodCall($node); }
        if ($kind === Node::KIND_PROPERTY_ACCESS) { return $this->inferPropertyAccess($node); }
        if ($kind === Node::KIND_CALL)        { return $this->inferCall($node); }
        if ($kind === Node::KIND_BLOCK)       { return $this->inferBlock($node); }
        if ($kind === Node::KIND_IF)          { return $this->inferIf($node); }
        if ($kind === Node::KIND_RETURN)      { return $this->inferReturn($node); }
        if ($kind === Node::KIND_CMP)         { return $this->inferCmp($node); }
        if ($kind === Node::KIND_CONCAT)      { return $this->inferConcat($node); }
        if ($kind === Node::KIND_ARRAY_ACCESS)    { return $this->inferArrayAccess($node); }
        if ($kind === Node::KIND_STATIC_CALL)     { return $this->inferStaticCall($node); }
        if ($kind === Node::KIND_NOT)         { return $this->inferNot($node); }
        if ($kind === Node::KIND_NEW_OBJ)         { return $this->inferNewObj($node); }
        if ($kind === Node::KIND_STORE_PROPERTY)  { return $this->inferStoreProperty($node); }
        if ($kind === Node::KIND_TERNARY)     { return $this->inferTernary($node); }
        if ($kind === Node::KIND_ADD)         { return $this->inferAdd($node); }
        if ($kind === Node::KIND_STORE_ELEMENT)   { return $this->inferStoreElement($node); }
        if ($kind === Node::KIND_SUB)         { return $this->inferSub($node); }
        if ($kind === Node::KIND_MUL)         { return $this->inferMul($node); }
        if ($kind === Node::KIND_DIV)         { return $this->inferDiv($node); }
        if ($kind === Node::KIND_MOD)         { return $this->inferMod($node); }
        if ($kind === Node::KIND_NEG)         { return $this->inferNeg($node); }
        if ($kind === Node::KIND_BITOP)       { return $this->inferBitOp($node); }
        if ($kind === Node::KIND_BITNOT)      { return $this->inferBitNot($node); }
        if ($kind === Node::KIND_CAST)        { return $this->inferCast($node); }
        if ($kind === Node::KIND_INSTANCEOF)  { return $this->inferInstanceof($node); }
        if ($kind === Node::KIND_NULLCOALESCE){ return $this->inferNullCoalesce($node); }
        if ($kind === Node::KIND_CLOSURE)     { return $this->inferClosure($node); }
        if ($kind === Node::KIND_INVOKE)      { return $this->inferInvoke($node); }
        if ($kind === Node::KIND_INCDEC)      { return $this->inferIncDec($node); }
        if ($kind === Node::KIND_STATIC_PROP) { return $node->type; }
        if ($kind === Node::KIND_CAUGHT_VALUE) { return $this->inferCaughtValue($node); }
        if ($kind === Node::KIND_STORE_STATIC_PROP) { return $this->inferStoreStaticProp($node); }
        if ($kind === Node::KIND_STATIC_LOCAL_DECL) { return $this->inferStaticLocalDecl($node); }
        if ($kind === Node::KIND_ISSET) { return $this->inferIsset($node); }
        if ($kind === Node::KIND_UNSET) { return $this->inferUnset($node); }
        if ($kind === Node::KIND_CLASS_NAME) { return $this->inferClassName($node); }
        if ($kind === Node::KIND_REF_ALIAS) { return $this->inferRefAlias($node); }
        if ($kind === Node::KIND_REF_BIND) { return $this->inferRefBind($node); }
        if ($kind === Node::KIND_REF_ADDR) { return $this->inferRefAddr($node); }
        if ($kind === Node::KIND_REF_CELL) { return $this->inferRefCell($node); }
        if ($kind === Node::KIND_THROW) { return $this->inferThrow($node); }
        if ($kind === Node::KIND_TRY_CATCH) { return $this->inferTryCatch($node); }
        if ($kind === Node::KIND_SPACESHIP)   { return $this->inferSpaceship($node); }
        if ($kind === Node::KIND_ECHO)        { return $this->inferEcho($node); }
        if ($kind === Node::KIND_WHILE)       { return $this->inferWhile($node); }
        if ($kind === Node::KIND_FOR)         { return $this->inferFor($node); }
        if ($kind === Node::KIND_DOWHILE)     { return $this->inferDoWhile($node); }
        if ($kind === Node::KIND_FOREACH)     { return $this->inferForeach($node); }
        if ($kind === Node::KIND_SWITCH)      { return $this->inferSwitch($node); }
        if ($kind === Node::KIND_MATCH)       { return $this->inferMatch($node); }
        if ($node instanceof Break_)    { $this->noteJump($node->level, false); return Type::void(); }
        if ($node instanceof Continue_) { $this->noteJump($node->level, true); return Type::void(); }
        if ($node instanceof Goto_)     { $this->noteGoto($node->label); return Type::void(); }
        if ($node instanceof Label_)    { $this->noteLabel($node->name); return Type::void(); }
        if ($kind === Node::KIND_YIELD) {
            $y = $node;
            if ($y->key !== null) {
                $kt = $this->inferNode($y->key);
                $this->genKeyType = $this->genKeyType === null
                    ? $kt : $this->unionTypes($this->genKeyType, $kt);
            }
            if ($y->value !== null) {
                $vt = $this->inferNode($y->value);
                $this->genValueType = $this->genValueType === null
                    ? $vt : $this->unionTypes($this->genValueType, $vt);
            }
            return Type::cell();
        }
        if ($kind === Node::KIND_SPREAD)          { return $this->inferSpread($node); }
        if ($kind === Node::KIND_ARRAY_LIT)       { return $this->inferArrayLit($node); }
        // `new $cls(...)`. The RESULT stays whatever lowering gave it — the
        // class is a runtime value — but the ARGUMENTS still have to be
        // inferred, and this arm was simply absent: every node under a dynamic
        // `new` kept its default `unknown`, including `$this` and an array
        // literal. symfony/cache CacheItem::pack is
        //   new $valueWrapper($this->value->value, $m + ['expiry' => …] + …)
        // and with both `+` operands erased, `inferAdd` saw no array, fell
        // through to arithmetic, and emitted `add i64` on two array POINTERS —
        // which clang rejects outright. The union operator was never the bug.
        if ($kind === Node::KIND_NEW_DYN_OBJ) {
            $nd = $node;
            $this->inferNode($nd->classExpr);
            foreach ($nd->args as $a) { $this->inferNode($a); }
            return $node->type;
        }
        if ($kind === Node::KIND_CLONE) {
            $cl = $node;
            $ot = $this->inferNode($cl->object);
            foreach ($cl->withProps as $pair) { $this->inferNode($pair->value); }
            $node->type = $ot;
            return $ot;
        }
        if ($kind === Node::KIND_DYN_PROP) { return $this->inferDynProp($node); }
        if ($kind === Node::KIND_STORE_DYN_PROP) { return $this->inferStoreDynProp($node); }
        return $node->type;
    }

    private function inferLoadLocal(LoadLocal $node): Type
    {
        $name = $node->name;
        // A ref-taken slot is a CELL wherever it is read, including through the
        // reference. Answered here rather than left to localTypes because a
        // store re-derives that map mid-walk.
        if ($node->arriving) { return $node->type; }
        if (isset($this->refCellLocalsCur[$name])) {
            $node->type = Type::cell();
            return $node->type;
        }
        if (isset($this->localTypes[$name])) {
            $node->type = $this->localTypes[$name];
        }
        return $node->type;
    }

    /** A store needing de-cellify: `$slotType` is a CONCRETE-element array
     *  (scalar/obj/nested-array element) and `$valueType` is a cell-element
     *  array. Mirrors EmitLlvmBuiltins::needsDeCellify (the emit side). */
    private function isDeCellifyStore(Type $slotType, Type $valueType): bool
    {
        if (!$slotType->isArray() || !$valueType->isArray()) { return false; }
        $se = $slotType->element;
        $ve = $valueType->element;
        if ($se === null || $ve === null) { return false; }
        if ($ve->kind !== Type::KIND_CELL) { return false; }
        $sk = $se->kind;
        return $sk === Type::KIND_INT || $sk === Type::KIND_FLOAT
            || $sk === Type::KIND_STRING || $sk === Type::KIND_BOOL
            || $sk === Type::KIND_OBJ || $sk === Type::KIND_ARRAY;
    }

    private function inferStoreLocal(StoreLocal $node): Type
    {
        $valueType = $this->inferNode($node->value);
        // a void call's value held in a temp (`@parse_str(implode('&', $q), $q)`: the result kept across the out-copy
        // of `$q`) is php's null
        if ($valueType->kind === Type::KIND_VOID) { $valueType = Type::null_(); }
        unset($this->narrowSlots[$node->name]);
        // The slot is a CELL for its whole lifetime — the store does not get to
        // narrow it back to what this particular value happens to be. The value
        // is still inferred above, because the emitter needs its type to know
        // WHAT to box.
        if (isset($this->refCellLocalsCur[$node->name])) {
            $this->localTypes[$node->name] = Type::cell();
            $node->type = Type::cell();
            return $node->type;
        }
        // `__main` binds every `global $x` name to the `@g_x` cell WITHOUT a
        // StaticLocalDecl_, so the cross-scope seeding in inferStaticLocalDecl
        // never runs here. Left alone, the top-level `$g = []` retypes the
        // global by that EMPTY literal (erased) and undoes the element joined
        // from the `$g[] = v` appends in other scopes — the read then guessed a
        // repr (`implode` over a string global printed `2.1e-314`). The unified
        // type wins over an erased store, and only over an erased one.
        if ($this->inMainBody
            && isset($this->mainGlobalNames[$node->name])
            && isset($this->globalVarTypes[$node->name])
            && $this->isErasedArrayType($valueType)) {
            $gt = $this->globalVarTypes[$node->name];
            if ($gt->isArray() && $gt->element !== null
                && $gt->element->kind !== Type::KIND_UNKNOWN) {
                $this->localTypes[$node->name] = $gt;
                $node->type = $gt;
                return $node->type;
            }
        }
        // A whole store into a GLOBAL whose unified element is a cell (another
        // scope stores a second kind into it) keeps the slot's cell-element
        // view: typing the name by the stored literal's concrete element read
        // the int another scope stored back as a string, in THIS scope, after
        // the call that stored it (`$g = ['a' => 'b']; setv(); $g['v']`). The
        // buffer's element hint describes the raw words, which the cell view
        // decodes; a call may rewrite the global anyway, so the concrete
        // narrowing was never sound across one.
        $globalBound = ($this->inMainBody && isset($this->mainGlobalNames[$node->name]))
            || isset($this->globalCellBound[$node->name]);
        if ($globalBound && isset($this->globalVarTypes[$node->name]) && $valueType->isArray()) {
            $gt = $this->globalVarTypes[$node->name];
            if ($gt->isArray() && $gt->element !== null
                && $gt->element->kind === Type::KIND_CELL
                && $gt->isAssoc() === $valueType->isAssoc()) {
                $this->localTypes[$node->name] = $gt;
                $node->type = $gt;
                return $node->type;
            }
        }
        // Kind-alias tracking: a re-store to $name drops any stale alias; a
        // `$name = $obj->kind` binding records it so a later `$name === KIND_X`
        // narrows $obj. (Object-reassignment is caught downstream: the narrow
        // gate requires $obj to still be typed base `Node`.)
        unset($this->kindAliasOf[$node->name]);
        if ($node->value->kind === Node::KIND_PROPERTY_ACCESS) {
            $pv = $node->value;
            if ($pv->property === 'kind' && $pv->object->kind === Node::KIND_LOAD_LOCAL) {
                $this->kindAliasOf[$node->name] = $pv->object->name;
            }
        }
        // A `++`'d string local rides a CELL: box every assignment so the slot is
        // uniformly tagged (a string cell here; an int/float cell after `++`
        // promotes a numeric string). The store NODE typed cell + a concrete value
        // triggers emitStoreLocal's box-back. {@see inferIncDec}
        //
        // Same discipline for a local a LOOP re-kinds ({@see loopMerge}): the slot
        // is polymorphic across the back-edge, so every store boxes and every read
        // dispatches by tag.
        if (isset($this->cellLoopLocals[$node->name])) {
            $slot = isset($this->numLoopLocals[$node->name]) ? Type::numericCell(Type::NUM_INT | Type::NUM_FLOAT) : Type::cell();
            $this->localTypes[$node->name] = $slot;
            $node->type = $slot;
            return $node->type;
        }
        // The same discipline one frame over: a BY-REF CAPTURED local whose two
        // frames disagreed is polymorphic across the CAPTURE, not across a back
        // edge. Without this arm the seed above is undone by the very first
        // store — `$max = 0` retypes the slot to int, and the closure's cell then
        // lands in it raw. {@see InferScans::scanByRefCaptureWiden}
        if (isset($this->cellCaptureLocals[$node->name])) {
            $this->localTypes[$node->name] = Type::cell();
            $node->type = Type::cell();
            return $node->type;
        }
        // The alias of a CELL slot stays a cell: a store boxes instead of retyping the word.
        if (isset($this->refBoundCell[$node->name])) {
            $this->localTypes[$node->name] = Type::cell();
            $node->type = Type::cell();
            return $node->type;
        }
        // A store through a reference to a typed scalar property lands in that property: it
        // takes the property's coercion and TypeError, and the slot keeps the property's type.
        if (isset($this->refHeldType[$node->name])) {
            $slotT = $this->refHeldType[$node->name];
            $node->value = \Compile\Mir\Passes\TypeCheck::coerceScalar($node->value, $slotT, $this->refHeldMsg[$node->name]);
            if ($slotT->kind === Type::KIND_FLOAT && $node->value->type->kind === Type::KIND_INT) {
                $node->value = new \Compile\Mir\Cast('float', $node->value, Type::float_());
            }
            // a bool slot takes any scalar as its truth value (php's weak mode)
            if ($slotT->kind === Type::KIND_BOOL && \in_array($node->value->type->kind, [Type::KIND_INT, Type::KIND_FLOAT, Type::KIND_STRING], true)) {
                $node->value = new \Compile\Mir\Cast('bool', $node->value, Type::bool_());
            }
            $this->localTypes[$node->name] = $slotT;
            $node->type = $slotT;
            return $slotT;
        }
        // The opposite pin: a slot whose representation a CALLEE owns
        // ({@see InferScans::scanRefPinnedNode} — `int &$pos` writes it back
        // raw), assigned a CELL. The slot cannot follow the value here, so the
        // value has to leave its box AT THE STORE. Typing the store NODE with
        // the SLOT type while the value stays a cell is the same (node ≠ value)
        // signal the box-back plant uses, read in the other direction by
        // {@see Passes\EmitLlvmLocals::emitStoreLocal}.
        if (isset($this->refPinnedLocals[$node->name])
            && $valueType->kind === Type::KIND_CELL) {
            $slotT = $this->localTypes[$node->name] ?? null;
            if ($slotT !== null && $this->isScalarReprKind($slotT)) {
                $node->type = $slotT;
                return $node->type;
            }
        }
        // A null-seeded accumulator a loop assigns an object ({@see loopMerge}):
        // the slot IS that object type, so the `$acc = null;` seed store must not
        // retype it back to KIND_NULL — the next read would fold `=== null` to a
        // constant again. The null itself stores raw as ptr 0, which is what the
        // pointer slot expects.
        if (isset($this->nullLoopLocals[$node->name])) {
            $nty = $this->nullLoopLocals[$node->name];
            $this->localTypes[$node->name] = $nty;
            $node->type = $nty;
            return $node->type;
        }
        // An empty `[]` of a name every other store binds to ONE nested array
        // type ({@see InferTypes::emptyLitNesting}): built as that type, so the
        // slot's element repr agrees on every path.
        if (isset($this->emptyLitNest[$node->name]) && $node->value instanceof ArrayLit
            && \count($node->value->elements) === 0) {
            $nt = $this->emptyLitNest[$node->name];
            $node->value->type = $nt;
            $this->localTypes[$node->name] = $nt;
            $node->type = $nt;
            return $nt;
        }
        // An array whose ELEMENT a loop proves ({@see loopMerge}): the entry seed
        // in inferFunctionOnce is not enough on its own, because the `$out = []`
        // store that follows it re-types the slot from the literal — and an empty
        // literal is `vec[unknown]`, which is exactly the type being escaped. Pin
        // the store the way the cell and null cases above pin theirs, so the slot
        // holds the merged element from its FIRST write and the index reads inside
        // the loop decode by it.
        if (isset($this->elemLoopLocals[$node->name])) {
            $ety = $this->elemLoopLocals[$node->name];
            $this->localTypes[$node->name] = $ety;
            $node->type = $ety;
            return $node->type;
        }
        if (isset($this->incStrLocals[$node->name])) {
            $this->localTypes[$node->name] = Type::cell();
            $node->type = Type::cell();
            return $node->type;
        }
        // De-cellify plant: a store to a concrete-element array PARAM from a
        // cell-element array value. The param's concrete type is authoritative
        // (a byref contract / typed slot), so keep it and mark the store NODE
        // with it — emitStoreLocal then rebuilds the value with each element
        // unboxed to the param's repr. Without this a cell-valued array bound
        // back to a typed param (uasort's `$arr = $new` undecorate) leaves boxed
        // values that a later typed read renders raw. {@see emitCellArrayToTyped}
        $pt = $this->currentParamTypes[$node->name] ?? null;
        // A concrete-element array stored through a BY-REF param that the emitter
        // CELLIFIES on the way in (an object list, or a cell/unknown-element
        // param: `EmitLlvmBuiltins::needsRefOutCellify` / `refStoreNeedsCellify`)
        // leaves a cell buffer in the slot, so the name reads as one from here on.
        // Typed by the value instead, the next `array_unshift` / `$sib[0] = v`
        // stored raw words into the cell buffer (#776).
        if ($pt !== null && isset($this->currentByRefParams[$node->name]) && $valueType->isArray()
            && $valueType->element !== null) {
            $vk = $valueType->element->kind;
            // (a CELL slot, `?array &$out`, takes the array flat instead: its buffer keeps the value's elements)
            $pe = $pt->isArray() ? $pt->element : null;
            if ($pe !== null && ($vk === Type::KIND_OBJ || ($vk !== Type::KIND_CELL && $vk !== Type::KIND_UNKNOWN
                && ($pe->kind === Type::KIND_CELL || $pe->kind === Type::KIND_UNKNOWN)))) {
                $ct = $valueType->withoutShape()->withElement(Type::cell());
                $this->localTypes[$node->name] = $ct;
                $node->type = $ct;
                return $ct;
            }
        }
        if ($pt !== null && $this->isDeCellifyStore($pt, $valueType)) {
            $this->localTypes[$node->name] = $pt;
            $node->type = $pt;
            return $pt;
        }
        // The mirror: a CELL-element array PARAM keeps its element channel
        // across a whole store. emitStoreLocal cellifies the value
        // ({@see refStoreNeedsCellify}); retyping the local to the literal's
        // `vec[obj]` made a later array_unshift store a raw pointer into that
        // cell buffer — the caller then read a denormal float (#776).
        if ($pt !== null && $pt->isArray() && !$pt->isShape()
            && $pt->element !== null && $pt->element->kind === Type::KIND_CELL
            && $valueType->isArray() && !$valueType->isShape()) {
            $this->seedCellElemLocal($node->name);
            $shape = $this->localTypes[$node->name];
            $vel = $valueType->element;
            if ($node->value->kind === Node::KIND_ARRAY_LIT || $vel === null
                || $vel->kind === Type::KIND_CELL || $vel->kind === Type::KIND_UNKNOWN) {
                $node->value->type = $shape;
            }
            $node->type = $shape;
            return $shape;
        }
        // A CONCRETE value stored into a CELL param slot. The caller NaN-boxed
        // that argument (a `string|array` / `mixed` param has no single machine
        // representation), so the slot is a cell on every path the store does not
        // take. Re-typing the local to the stored value's concrete type made the
        // two paths disagree: the reader took the raw path and inttoptr'd the tag
        // bits of the boxed value. Keep the slot a cell and let emitStoreLocal's
        // box-back tag the stored value.
        //
        //     function f(string|array $m) {          // symfony FormatterHelper
        //         if (!is_array($m)) { $m = [$m]; }  // raw vec into a cell slot
        //         return implode('|', $m);           // read the array arg as a ptr
        //     }
        //
        // count() SIGSEGV'd, implode() returned ''.
        if ($pt !== null && $pt->kind === Type::KIND_CELL
            && $valueType->kind !== Type::KIND_CELL
            && $valueType->kind !== Type::KIND_UNKNOWN) {
            $this->localTypes[$node->name] = Type::cell();
            $node->type = Type::cell();
            return $node->type;
        }
        // A `[]` handed by reference to a concrete-element param takes that param's type
        // ({@see InferScans::scanByRefElemWiden}) — the `@var` the binding does not spell.
        if ($node->declaredType === null && $node->value instanceof \Compile\Mir\ArrayLit && $node->value->elements === []
            && !isset($this->cellElemLocals[$node->name])) {
            $at = $this->byRefAdoptLocals[$this->inferFnName . "\0" . $node->name] ?? null;
            if ($at !== null) {
                $node->value->type = $at;
                $this->localTypes[$node->name] = $at;
                $node->type = $at;
                return $at;
            }
        }
        // An inline `/** @var T $x */` on the binding is authoritative: seed the
        // slot with the declared type (retyping an array-literal init to match
        // its shape) so later element reads resolve. Wins over the heuristics.
        // …except an ARRAY claim over a value that is `mixed` by its own type:
        // nothing makes it one, and a docblock is not checked by php.
        // `/** @var RouteCollection[] $imported */ $imported = $this->import(…)
        // ?: []` holds a single collection, which the next line wraps after
        // `!\is_array($imported)` — folded to false, and no route loaded.
        //
        // …and except an array slot whose ELEMENT repr is a cell (cellElemLocals:
        // a by-ref callee such as array_splice writes foreign elements into it).
        // `@var int[]` names the values, not the buffer: pinned to vec[int] here
        // while every `$x[] = v` boxed into vec[cell], the merges joined the two
        // to vec[unknown] and a load read a buffer of mixed raw and boxed words.
        // The cell arm below builds the slot the way the element stores see it.
        if ($node->declaredType !== null
            && !($node->declaredType->isArray() && $valueType->kind === Type::KIND_CELL)
            && !(isset($this->cellElemLocals[$node->name]) && $node->declaredType->isArray()
                && !$node->declaredType->isShape() && $valueType->isArray())) {
            $dt = $node->declaredType;
            if ($node->value->kind === Node::KIND_ARRAY_LIT && $dt->isArray()) {
                $node->value->type = $dt;
            }
            $this->localTypes[$node->name] = $dt;
            $node->type = $dt;
            return $dt;
        }
        // A record local (all-string-key literal, never mutated) keeps its
        // {@see Type::record} shape — the literal already carries the field
        // types; hold them on the slot so json_encode($local) can specialize.
        if (isset($this->recordLocals[$node->name]) && $valueType->isRecord()) {
            $this->localTypes[$node->name] = $valueType;
            $node->type = $valueType;
            return $valueType;
        }
        // An empty `[]` bound to a string-keyed local is an assoc, not a vec:
        // retype the literal so it emits an assoc buffer (its element type is
        // refined by the subsequent string-keyed stores in inferStoreElement).
        if (isset($this->assocLocals[$node->name])
            && $node->value->kind === Node::KIND_ARRAY_LIT
            && $valueType->isVec()
            && \count($node->value->elements) === 0) {
            // A cell-keyed local (`$o[$dynKey]=…`) carries dynamic int-or-string
            // keys → assoc[cell,*]; a plain string-keyed local → assoc[string,*].
            $keyType = isset($this->cellKeyLocals[$node->name]) ? Type::cell() : Type::string_();            $valueType = Type::assoc($keyType, Type::unknown());
            $node->value->type = $valueType;
        }
        // A nested-subscript mixed local (nestedCellVecLocals) keeps a vec[cell]
        // VALUE element across binding: the outer `[]` init must emit an array
        // whose elements are inner cell-vecs, so `$a[k][…] = scalar` boxes.
        if (isset($this->nestedCellVecLocals[$node->name]) && $valueType->isArray()) {
            $val = Type::vec(Type::cell());
            $keyType = isset($this->cellKeyLocals[$node->name]) ? Type::cell() : Type::string_();
            $shape = isset($this->assocLocals[$node->name])
                ? Type::assoc($keyType, $val) : Type::vec($val);
            $node->value->type = $shape;
            $this->localTypes[$node->name] = $shape;
            $node->type = $shape;
            return $shape;
        }
        // A mixed-array slot (cellElemLocals) keeps its CELL element when bound
        // to an array literal: the `[]`/`[…]` init would otherwise re-narrow the
        // slot to the literal's element, leaving later string/scalar stores
        // unboxed. Retype the literal to the cell shape so it emits a cell buffer.
        if (isset($this->cellElemLocals[$node->name]) && $valueType->isArray()) {
            $keyType = isset($this->cellKeyLocals[$node->name]) ? Type::cell() : Type::string_();
            $shape = isset($this->assocLocals[$node->name])
                ? Type::assoc($keyType, Type::cell()) : Type::vec(Type::cell());
            // Only a LITERAL is re-typed — it is built where it stands. Any other
            // concrete-element array (a typed param, a call result) already HAS
            // its representation: re-labelling its node claimed `$p` held cells
            // while its buffer held raw ints. The store converts it instead
            // ({@see EmitLlvmLocals::emitStoreLocal}, forward-cellify).
            $vel = $valueType->element;
            if ($node->value->kind === Node::KIND_ARRAY_LIT || $vel === null
                || $vel->kind === Type::KIND_CELL || $vel->kind === Type::KIND_UNKNOWN) {
                $node->value->type = $shape;
            }
            $this->localTypes[$node->name] = $shape;
            $node->type = $shape;
            return $shape;
        }
        // A float-slot local keeps FLOAT even on an int/bool store: the store
        // NODE is typed float while its VALUE stays int — the precise (float
        // store, int value) combo emitStoreLocal coerces with a sitofp. Without
        // this a `$s = 0` init re-types the slot to int and the loop back-edge
        // merge erases it (int ∪ float → unknown → float bits read as garbage).
        if (isset($this->floatLocals[$node->name])
            && !isset($this->assocLocals[$node->name])
            && ($valueType->kind === Type::KIND_INT || $valueType->kind === Type::KIND_BOOL)) {
            $this->localTypes[$node->name] = Type::float_();
            $node->type = Type::float_();
            return Type::float_();
        }
        $this->localTypes[$node->name] = $valueType;
        $node->type = $valueType;
        return $valueType;
    }

    private function inferStoreStaticProp(StoreStaticProp_ $n): Type
    {
        $n->type = self::assignedType($this->inferNode($n->value), $n->declared);
        return $n->type;
    }

    private function inferThrow(Throw_ $n): Type
    {
        $this->inferNode($n->value);
        return Type::void();
    }

    private function inferTryCatch(TryCatch_ $n): Type
    {
        $saved = $this->localTypes;
        // Every store the try makes is a state a throw can leave for the catch,
        // not only its end: {@see noteTryStore} pins a name any of them re-kinds.
        $this->tryStoreFrames[] = $saved;
        foreach ($n->tryBody as $s) { $this->inferNode($s); }
        \array_pop($this->tryStoreFrames);
        $tryEnd = $this->localTypes;
        // A catch is entered from ANY point of the try, so it sees the entry
        // map and the try's end at once; the paths out are the try's end and
        // every catch's. A name they re-kind is joined like a loop's.
        $catchEntry = $this->joinLocals($saved, $tryEnd);
        $exit = self::stmtsDiverge($n->tryBody) ? null : $tryEnd;
        foreach ($n->catches as $c) {
            $this->localTypes = $catchEntry;
            foreach ($c->body as $s) { $this->inferNode($s); }
            if (!self::stmtsDiverge($c->body)) {
                $exit = $exit === null ? $this->localTypes : $this->joinLocals($exit, $this->localTypes);
            }
        }
        $this->localTypes = $exit ?? $catchEntry;
        foreach ($n->finallyBody as $s) { $this->inferNode($s); }
        return Type::void();
    }

    private function inferRefBind(RefBind_ $node): Type
    {
        $t = $this->inferNode($node->call);
        // `$r = &f()` aliases the SLOT `f` returned the address of, and a by-ref
        // return never went through the uniform closure ABI's boxToCell — the
        // address is taken BEFORE it ({@see EmitLlvmModule::emitReturn}). So a
        // CELL claim here is not merely imprecise, it is wrong in the one way
        // that corrupts the aliased storage: the local's repr drives the
        // element write-back, and `$r[] = x` would `__mir_array_cow_cell` +
        // `box_array` and store a TAGGED word into a slot its owner reads raw.
        // `implode($h->items)` then dereferenced the tag bits.
        //
        // The cell comes from the callee being a bare `\Closure`, whose invoke
        // is typed cell because the ABI usually boxes ({@see
        // InferCalls::inferInvoke}) — true for a normal closure, never for this
        // one. Erased is the honest answer: it is the repr the slot already has.
        //
        // A named function / method / static call is the other case: a by-ref function returning its untyped
        // by-ref parameter (`function &id(&$p) { return $p; }`) hands back the
        // address of a slot that IS a cell, so the alias is a cell and a store
        // through it boxes.
        // Natively a dynamic `$r = &$f()` always binds a box of a cell (the thunk's REF answer, else a fresh box:
        // MemoryAbi::THUNK_REF_ARGC), so the alias IS a cell there.
        if ($t->kind === Type::KIND_CELL && $node->call->kind === Node::KIND_INVOKE && \Manticore\CompileArgs::$backend !== 'native') { $t = Type::unknown(); }
        $this->localTypes[$node->target] = $t;
        unset($this->refHeldType[$node->target], $this->refHeldMsg[$node->target], $this->refBoundCell[$node->target]);
        if ($t->kind === Type::KIND_CELL) { $this->refBoundCell[$node->target] = true; }
        return Type::void();
    }

    private function inferRefAddr(\Compile\Mir\RefAddr_ $node): Type
    {
        $t = $this->inferNode($node->lvalue);
        // Natively every array slot is one buffer representation whatever its element class (the run-time hint says), so
        // an erased alias of the array properties (`$r = &$this->$name`) is an erased array, not an untyped word.
        $this->localTypes[$node->target] = $node->erased
            ? ($t->isArray() && \Manticore\CompileArgs::$backend === 'native' ? Type::vec(Type::unknown()) : Type::unknown()) : $t;
        unset($this->refHeldType[$node->target], $this->refHeldMsg[$node->target], $this->refBoundCell[$node->target]);
        // The alias of a CELL slot (an untyped property, a cell element) stays a cell: what other holders store
        // there is not this name's flow, so a store boxes and a read is the cell, never the last value stored here.
        if (!$node->erased && $t->kind === Type::KIND_CELL) { $this->refBoundCell[$node->target] = true; }
        // A reference to a typed scalar property keeps the property's type: php coerces (or
        // throws) what is stored through it, and the slot is the property's raw word.
        $pa = $node->lvalue;
        if (!$node->erased && $pa instanceof PropertyAccess_ && $this->isScalarReprKind($t)) {
            $cls = $pa->object->type->class ?? '';
            while ($cls !== '' && isset($this->classes[$cls])) {
                $cd = $this->classes[$cls];
                if (isset($cd->propertyTypes[$pa->property])) {
                    $this->refHeldType[$node->target] = $t;
                    $this->refHeldMsg[$node->target] = 'Cannot assign string to reference held by property '
                        . $cls . '::$' . $pa->property . ' of type ' . $t->toString();
                    break;
                }
                $cls = $cd->parent;
            }
        }
        return Type::void();
    }

    /**
     * A reference cell is a CELL, whatever its target's type is. That is the
     * point of it: the value became self-describing so it could be stored, and
     * the element channel that receives it must widen to match — a `[&$a, &$b]`
     * of two ints is NOT a `vec[int]`.
     *
     * The lvalue is still inferred, for its own side effects on the local types.
     */
    private function inferRefCell(\Compile\Mir\RefCell_ $node): Type
    {
        // ⚠ Via Walk — trait, see collectRefCellLocals.
        $kids = \Compile\Mir\Walk::children($node);
        $this->inferNode($kids[0]);
        return Type::cell();
    }

    private function inferRefAlias(RefAlias_ $n): Type
    {
        if (isset($this->localTypes[$n->source])) {
            $this->localTypes[$n->target] = $this->localTypes[$n->source];
        }
        unset($this->refHeldType[$n->target], $this->refHeldMsg[$n->target], $this->refBoundCell[$n->target]);
        return Type::void();
    }

    private function inferClassName(ClassName_ $n): Type
    {
        $this->inferNode($n->operand);
        $n->type = Type::string_();
        return $n->type;
    }

    private function inferIsset(Isset_ $n): Type
    {
        foreach ($n->targets as $t) {
            $this->inferNode($t);
            if ($t->kind === Node::KIND_ARRAY_ACCESS) { $t->shapeCheck = 0; }
        }
        $n->type = Type::bool_();
        return $n->type;
    }

    private function inferUnset(Unset_ $n): Type
    {
        foreach ($n->targets as $t) { $this->inferNode($t); }
        return Type::void();
    }

    /**
     * The object a `catch (A | B $e)` binds is one of its classes: their join
     * ({@see unionTypes} — a common ancestor or interface). A join that is not
     * an object (a class this module does not know) keeps the first class.
     */
    private function inferCaughtValue(\Compile\Mir\CaughtValue_ $n): Type
    {
        $t = null;
        foreach ($n->types as $cls) {
            $o = Type::obj($cls);
            $t = $t === null ? $o : $this->unionTypes($t, $o);
        }
        if ($t === null || ($t->kind !== Type::KIND_OBJ && $t->kind !== Type::KIND_UNION)) {
            $t = Type::obj(\count($n->types) > 0 ? $n->types[0] : 'Throwable');
        }
        $n->type = $t;
        return $t;
    }

    private function inferStaticLocalDecl(StaticLocalDecl_ $n): Type
    {
        $t = $n->type;
        if ($n->init !== null) {
            $t = $this->inferNode($n->init);
            // Its stores disagree with the initialiser: the slot is a cell
            // ({@see scanStaticLocalTypes}).
            if (isset($this->staticLocalTypes[$n->cell])
                && $this->staticLocalTypes[$n->cell]->kind === Type::KIND_CELL) {
                $t = Type::cell();
            }
            // Its ELEMENT stores disagree with the initialiser's element: the
            // array's element is a cell ({@see scanStaticLocalTypes}).
            $st = $this->staticLocalTypes[$n->cell] ?? null;
            if ($st !== null && $st->isArray() && $t->isArray() && $st->element !== null
                && ($st->element->kind === Type::KIND_CELL || $this->isErasedArrayType($t))) {
                $t = $st;
            }
        }
        // A global-backed decl (`global $g`) is hard-lowered `int`; seed its
        // unified cross-scope type ({@see scanGlobalTypes}) so a pure-read scope
        // (`global $g; return $g;`) carries the real string/obj/array type.
        elseif (\str_starts_with($n->cell, '@g_')
                && isset($this->globalVarTypes[$n->name])) {
            $t = $this->globalVarTypes[$n->name];
        }
        // `static $x;` — no initialiser to type it from, and its value survives
        // the call, so the read at the top of the NEXT call is not reachable
        // from the store that filled it. Seed from the join of every store in
        // this function ({@see scanStaticLocalTypes}).
        elseif (isset($this->staticLocalTypes[$n->cell])) {
            $t = $this->staticLocalTypes[$n->cell];
        }
        $this->localTypes[$n->name] = $t;
        $this->globalBackedNames[$n->name] = true;
        if (\str_starts_with($n->cell, '@g_')) { $this->globalCellBound[$n->name] = true; }
        $n->type = $t;
        return $t;
    }

    private function inferAdd(Add $n): Type
    {
        // `+` on arrays is PHP's UNION operator, not arithmetic: the left
        // array's keys win and the right fills the gaps. Only `+` has this
        // meaning (`-`/`*` on arrays is a TypeError), so it lives here and not
        // in the shared arithType. Typing the node KIND_ARRAY is what makes
        // InferAllocKind treat it as a fresh allocation, InsertMemoryOps release
        // it, and emitArith route to __mir_array_union instead of `add i64`.
        $t = $this->arrayUnionType($n->left, $n->right);
        if ($t === null) { $t = $this->arithType($n->left, $n->right); }
        $n->type = $t;
        return $t;
    }

    /** An array's element type when it carries real evidence, else null (an
     *  absent or UNKNOWN element — e.g. the `[]` literal — proves nothing). */
    private function elemEvidence(Type $t): ?Type
    {
        $e = $t->element;
        if ($e === null || $e->kind === Type::KIND_UNKNOWN) { return null; }
        return $e;
    }

    /**
     * The result type of an array `+`, or null when neither side is an array.
     * The union keeps the LEFT shape and merges the right's element/key — a
     * differing element on either side floors to a cell, since the result
     * carries both.
     */
    /** `$known + <erased>`: the known side's keys with a cell element. */
    private function unionWithErased(Type $known): Type
    {
        $e = $known->element;
        // (a literal shape claims its own keys and elements, not the erased side's: a cell-keyed assoc, as below)
        if ($known->isShape()) { return Type::assoc(Type::cell(), Type::cell()); }
        if ($e === null || $e->kind === Type::KIND_CELL || $e->kind === Type::KIND_UNKNOWN) {
            return $known;
        }
        return $known->key !== null ? Type::assoc($known->key, Type::cell()) : Type::vec(Type::cell());
    }

    private function erasedArr(Node $n, Type $t): bool
    {
        // ponytail: property reads only; a local that held `[]` is typed the same and is no evidence ({@see elemEvidence})
        return !$t->isShape() && ($t->element === null || $t->element->kind === Type::KIND_UNKNOWN)
            && ($n instanceof \Compile\Mir\PropertyAccess_ || $n instanceof \Compile\Mir\StaticProp_);
    }

    private function isArrayHintedParamLoad(Node $n): bool
    {
        return $n->kind === Node::KIND_LOAD_LOCAL && isset($this->arrayHintedParamNames[$n->name])
            && ($this->currentParamTypes[$n->name] ?? null) !== null
            && !$n->type->isArray();
    }

    private function arrayUnionType(Node $left, Node $right): ?Type
    {
        $lt = $this->inferNode($left);
        $rt = $this->inferNode($right);
        if (!$lt->isArray() && !$rt->isArray()) {
            // Two bare `array` params erase to unknown, but PHP guarantees arrays:
            // `+` is the union, not `add i64` over two pointers.
            if ($this->isArrayHintedParamLoad($left) && $this->isArrayHintedParamLoad($right)) {
                return Type::assoc(Type::cell(), Type::cell());
            }
            return null;
        }
        // Only one side typed as an array: the other is erased (unknown/cell).
        // Its buffer may carry another element hint, and then the runtime
        // union is a CELL buffer ({@see UnifiedArrayRuntime::emitArrayUnion}) —
        // a cell element reads either shape through the hint, the known side's
        // raw element reads only its own.
        if (!$rt->isArray()) { return $this->unionWithErased($lt); }
        if (!$lt->isArray()) { return $this->unionWithErased($rt); }
        // An UNKNOWN element of a property read is an erased array (a bare `array` property): its buffer carries its
        // own element hint, as an erased side above.
        // (a literal shape on the other side carries its keys, not the erased side's: a cell-keyed assoc)
        if ($this->erasedArr($left, $lt)) { return $rt->isShape() ? Type::assoc(Type::cell(), Type::cell()) : $this->unionWithErased($rt); }
        if ($this->erasedArr($right, $rt)) { return $lt->isShape() ? Type::assoc(Type::cell(), Type::cell()) : $this->unionWithErased($lt); }
        // An absent / UNKNOWN element is NO EVIDENCE, not a conflict: `[] + $l`
        // copies `$l`'s slots verbatim, so the result has exactly `$l`'s element
        // repr. Flooring that to a cell made the reader unbox raw string
        // pointers and print denormal floats.
        $le = $this->elemEvidence($lt);
        $re = $this->elemEvidence($rt);
        $elem = $le === null ? $re : ($re === null ? $le
            : ($this->sameElemShape($le, $re) ? $le : Type::cell()));
        if ($elem === null) { $elem = Type::unknown(); }
        // A KEYED side (string or cell key) wins: a union NEVER renumbers, so a vec+assoc
        // result keeps the keys the keyed side contributes. Keyed-ness, not isAssoc(): a
        // cell-keyed operand (a `T[]` return over an erased body) answers isVec(), and the
        // result fell to a vec whose packed reader walked its string keys as ints.
        if ($lt->key !== null || $rt->key !== null) {
            $lk = $lt->key;
            $rk = $rt->key;
            $key = $lk === null ? $rk : ($rk === null ? $lk
                : ($this->sameElemShape($lk, $rk) ? $lk : Type::cell()));
            if ($key === null) { $key = Type::string_(); }
            return Type::assoc($key, $elem);
        }
        return Type::vec($elem);
    }

    private function inferSub(Sub $n): Type { $t = $this->arithType($n->left, $n->right); $n->type = $t; return $t; }

    private function inferMul(Mul $n): Type { $t = $this->arithType($n->left, $n->right); $n->type = $t; return $t; }

    private function inferDiv(Div $n): Type
    {
        $lt = $this->inferNode($n->left);
        $rt = $this->inferNode($n->right);
        // PHP `/` is float UNLESS both operands are int and evenly divisible
        // (then int): int|float whenever both sides may be an int, from the
        // first inference on (a closure capture or a return typed here must
        // not see a float that InlineClosures' `__mc_int_div` later makes an
        // int|float). Two literals are folded by ConstFold when exact, so an
        // unfolded pair is a float. The backends keep the result unboxed
        // (docs/design/numeric-union.md).
        $t = $this->operatorHookType($lt, $rt);
        if ($t === null) {
            $t = Type::float_();
            $lits = $n->left->kind === Node::KIND_INT_CONST && $n->right->kind === Node::KIND_INT_CONST;
            if ($lt->isNumPure() && $rt->isNumPure() && !$lits
                && (Type::numericAtomsOf($lt) & Type::NUM_INT) !== 0 && (Type::numericAtomsOf($rt) & Type::NUM_INT) !== 0) {
                $t = Type::numericCell(Type::NUM_INT | Type::NUM_FLOAT);
            }
        }
        $n->type = $t;
        return $t;
    }

    private function inferMod(Mod $n): Type
    {
        $lt = $this->inferNode($n->left);
        $rt = $this->inferNode($n->right);
        $t = $this->operatorHookType($lt, $rt) ?? Type::int_();
        $n->type = $t;
        return $t;
    }

    /**
     * Operator overloading ({@see InlineClosures::tryOperator}): when either operand is a
     * statically typed object whose class declares `__operator`, the arithmetic node
     * yields that hook's return type — not int/float — so the local it is stored in
     * keeps its object type and the rewrite sees it. Null otherwise.
     */
    private function operatorHookType(Type $l, Type $r): ?Type
    {
        foreach ([$l, $r] as $t) {
            if ($t->kind !== Type::KIND_OBJ || $t->class === null) { continue; }
            if (!$this->classImplementsT($t->class, 'Manticore\\Overloadable')) { continue; }
            $decl = $this->resolveMethodClass($t->class, '__operator');
            if ($decl === '') { continue; }
            return $this->sigs[$decl . '____operator'] ?? null;
        }
        return null;
    }

    private function inferNeg(Neg $node): Type
    {
        $t = $this->inferNode($node->operand);
        $hook = $this->operatorHookType($t, $t);
        if ($hook !== null) { $node->type = $hook; return $hook; }
        if ($t->kind === Type::KIND_FLOAT) {
            $node->type = Type::float_();
        } else if ($t->kind === Type::KIND_INT) {
            $node->type = Type::int_();
        } else if ($t->isNumericCell()) {
            // `-$x` on an int|float cell stays a dynamic numeric cell (EmitLlvm
            // negates via tagged_sub, preserving the runtime tag).
            $node->type = Type::numericCell(Type::arithAtoms($t, $t));
        } else if ($t->kind === Type::KIND_CELL) {
            // A mixed/untyped operand is unboxed to int and negated as a raw
            // integer (EmitLlvm coerceArithOperand) → the result is an int.
            $node->type = Type::int_();
        }
        return $node->type;
    }

    private function inferNot(Not_ $node): Type
    {
        $this->inferNode($node->operand);
        return $node->type;
    }

    /**
     * `&` `|` `^` over two STRINGS are byte-wise and answer a string (Zend's
     * `bitwise_*_function`); every other pair is the integer op. A pair that
     * only MAY hold two strings — a cell on either side — decides at run time
     * and answers a cell. Shifts are integer-only.
     */
    private function inferBitOp(\Compile\Mir\BitOp $node): Type
    {
        $l = $this->inferNode($node->left);
        $r = $this->inferNode($node->right);
        $op = $node->op;
        if ($op === 'and' || $op === 'or' || $op === 'xor') {
            if ($l->kind === Type::KIND_STRING && $r->kind === Type::KIND_STRING) {
                $node->type = Type::string_();
            } elseif ($this->bitMayBeString($l) && $this->bitMayBeString($r)) {
                $node->type = Type::cell();
            } else {
                $node->type = Type::int_();
            }
        }
        return $node->type;
    }

    private function inferBitNot(\Compile\Mir\BitNot_ $node): Type
    {
        $t = $this->inferNode($node->operand);
        if ($t->kind === Type::KIND_STRING) {
            $node->type = Type::string_();
        } elseif ($this->bitMayBeString($t)) {
            $node->type = Type::cell();
        } else {
            $node->type = Type::int_();
        }
        return $node->type;
    }

    /** A string, or a non-numeric cell whose arms (if named) include a string.
     *  An ERASED (`unknown`) word stays on the integer path, as it does for `+`. */
    private function bitMayBeString(Type $t): bool
    {
        if ($t->kind === Type::KIND_STRING) { return true; }
        if ($t->kind !== Type::KIND_CELL || $t->numeric) { return false; }
        if (\count($t->atoms) === 0) { return true; }
        foreach ($t->atoms as $a) {
            if ($a->kind === Type::KIND_STRING) { return true; }
        }
        return false;
    }

    private function inferConcat(Concat $node): Type
    {
        $this->inferNode($node->left);
        $this->inferNode($node->right);
        return $node->type; // always string
    }

    /** `<=>` always yields an int; both operands still need inferring. */
    private function inferSpaceship(\Compile\Mir\Spaceship $node): Type
    {
        $this->inferNode($node->left);
        $this->inferNode($node->right);
        return Type::int_();
    }

    private function inferCmp(Cmp $node): Type
    {
        $this->inferNode($node->left);
        $this->inferNode($node->right);
        return $node->type;
    }

    private function inferEcho(Echo_ $node): Type
    {
        foreach ($node->exprs as $e) {
            $this->inferNode($e);
        }
        return $node->type;
    }

    /** A call back into the function being inferred: a plain call to it, or a method call on `$this` / `self::` to its own method. */
    private function isSelfCall(Node $v): bool
    {
        if ($v instanceof Call) {
            return $v->function === $this->inferFnName;
        }
        if ($v instanceof \Compile\Mir\MethodCall_) {
            $o = $v->object;
            return $o instanceof LoadLocal && $o->name === 'this'
                && \str_ends_with($this->inferFnName, '__' . $v->method);
        }
        return false;
    }

    /**
     * `$v` reads a call still typed `unknown` to the function being inferred, or to an untyped function that calls back
     * into it (mutual recursion). Plain calls only: a method call may dispatch to an override.
     */
    private function readsRecursion(Node $v): bool
    {
        if ($v instanceof Call && $v->type->kind === Type::KIND_UNKNOWN
            && ($v->function === $this->inferFnName || $this->callsBackInto($v->function, $this->inferFnName))) {
            return true;
        }
        if ($v->kind === Node::KIND_CLOSURE) { return false; }
        foreach (Walk::children($v) as $c) {
            if ($this->readsRecursion($c)) { return true; }
        }
        return false;
    }

    /** Untyped user function `$g` reaches `$target` through plain calls to untyped functions. */
    private function callsBackInto(string $g, string $target): bool
    {
        /** @var array<string, bool> $seen */
        $seen = [];
        $stack = [$g];
        while ($stack !== []) {
            $name = \array_pop($stack);
            if (isset($seen[$name])) { continue; }
            $seen[$name] = true;
            $fd = $this->fnByName[$name] ?? null;
            if ($fd === null || $fd->isExtern || ($this->sigs[$name] ?? $fd->returnType)->kind !== Type::KIND_UNKNOWN) { continue; }
            if (!isset($this->recCallees[$name])) {
                /** @var array<string, bool> $cs */
                $cs = [];
                $this->collectPlainCallees($fd->body, $cs);
                $this->recCallees[$name] = $cs;
            }
            foreach ($this->recCallees[$name] as $c => $_) {
                if ($c === $target) { return true; }
                $stack[] = $c;
            }
        }
        return false;
    }

    /** @param array<string, bool> $out */
    private function collectPlainCallees(Node $n, array &$out): void
    {
        if ($n instanceof Call) { $out[$n->function] = true; }
        foreach (Walk::children($n) as $c) { $this->collectPlainCallees($c, $out); }
    }

    private function inferReturn(Return_ $node): Type
    {
        $value = $node->value;
        if ($value === null) { $this->fnBareReturn = true; }
        if ($value !== null) {
            $rt = $this->inferNode($value);
            // `return self(...)` on every path: the function yields a value only if some call does ({@see inferFunctionOnce})
            $rec = $rt->kind === Type::KIND_UNKNOWN && !isset($this->recOff[$this->inferFnName]) && $this->readsRecursion($value);
            if ($rt->kind === Type::KIND_UNKNOWN && ($rec || $this->isSelfCall($value))) {
                $this->fnSelfReturns++;
                if ($rec) {
                    // a recursion adds nothing the other returns do not (by induction on the call depth)
                    $this->fnRecExcluded = true;
                    return $node->type;
                }
            } else {
                $this->fnOtherReturns++;
            }
            if ($this->fnReturnUnion === null) {
                $this->fnReturnUnion = $rt;
            } else {
                $merged = $this->fnReturnUnion->unionWith($rt);
                // Returns of DISTINCT concrete value kinds (`return "big"`;
                // `return 1.5`; `return $n`) collapse to `unknown`; unify on a
                // cell so the inferred return type is `mixed` (adopted below) —
                // emitReturn boxes each return, callers dispatch by tag. Mirrors
                // inferTernary/inferMatch.
                if ($merged->kind === Type::KIND_UNKNOWN
                    && ($this->fnReturnUnion->kind === Type::KIND_CELL
                        || $this->erasedJoinBoxes($this->fnReturnUnion, $rt)
                        || $rt->kind === Type::KIND_CELL
                        || ($this->isValueKind($this->fnReturnUnion) && $this->isValueKind($rt)))) {
                    // All-numeric returns (int|float) → a numeric cell so the
                    // caller can arith-promote; else a plain mixed cell.
                    $merged = $this->unifyToCell($this->fnReturnUnion, $rt);
                }
                // A NULL arm paired with a concrete value — `return null;` beside
                // `return explode(…)`, i.e. every `?array`/`?string` function.
                // KIND_NULL is not a value kind and unionWith has no rule for it,
                // so the merge above leaves `unknown` and the caller renders the
                // raw pointer as `int(<ptr>)`. Pair them the way inferTernary
                // already does ({@see nullableOf}): a tagged cell, so the null
                // renders NULL and the value keeps its own type by tag.
                //
                // An ARRAY arm keeps its ARRAY type — it does NOT become a cell.
                // A null rides an array slot RAW as ptr 0 and an allocated `[]`
                // is a real pointer, so the two never collide; every array
                // consumer (count / foreach / `[]` / `=== null`) already reads
                // it raw. Cellifying instead hands a tagged value to a bare
                // `array` param — which lowers to a RAW pointer — and faults:
                // MEASURED, it SIGSEGVs the self-build in `defaultFillArgs`
                // (`$params` from a `?array` fn, deref'd as 0xfff7…).
                if ($merged->kind === Type::KIND_UNKNOWN) {
                    if ($this->fnReturnUnion->kind === Type::KIND_NULL && $rt->isArray()) {
                        $merged = $rt;
                    } elseif ($rt->kind === Type::KIND_NULL && $this->fnReturnUnion->isArray()) {
                        $merged = $this->fnReturnUnion;
                    }
                }
                $this->fnReturnUnion = $merged;
            }
        }
        return $node->type;
    }

    private function inferBlock(Block $node): Type
    {
        $last = null;
        foreach ($node->stmts as $s) {
            $last = $this->inferNode($s);
        }
        // A VALUE block built untyped (LowerFromAst::wrapCallPost, hoistLvalueExpr)
        // is its last node's value on every run — a later run may re-type that node
        // (obj -> cell), and a stale block type boxes the new word as the old kind.
        if (($node->fromLast || $node->type->kind === Type::KIND_UNKNOWN) && $last !== null) { $node->type = $last; }
        return $node->type;
    }

    /**
     * Type the two branches independently against snapshots of the
     * incoming local map, then union per-local at the merge.
     */
    private function inferIf(If_ $node): Type
    {
        $this->inferNode($node->cond);
        $saved = $this->localTypes;
        $savedNs = $this->narrowSlots;
        // Flow-typing: narrow a local inside the then-branch from the guard.
        $this->narrowFromCond($node->cond);
        $this->inferNode($node->then);
        $thenLocals = $this->localTypes;
        $thenNs = $this->narrowSlots;
        // A branch that DIVERGES (ends in return/throw) never reaches the merge,
        // so its narrowed locals must not flow past the `if` — else a guard like
        // `if ($v instanceof C) { ...; return; }` leaves `$v` mistyped (non-cell)
        // for the fall-through, and a later cell op reads it raw → crash.
        $thenDiv = $this->blockDiverges($node->then);
        if ($node->else === null) {
            $thenSlots = $this->slotView($thenLocals, $thenNs, $savedNs);
            $savedSlots = $this->slotView($saved, $savedNs, $thenNs);
            $this->planMergeShadow($node, $thenSlots, $savedSlots);
            if ($thenDiv) {
                // `if (NEG) return/throw;` — the fall-through is the NEGATION of
                // the guard, so narrow as if the un-negated form held below
                // (`if ($x->kind !== KIND_X) return;` ⇒ `$x` IS X afterwards).
                $this->localTypes = $saved;
                $this->narrowSlots = $savedNs;
                $this->narrowFromNegatedCond($node->cond);
            } else {
                // A guard narrows the READ, not the slot: past the merge an
                // unstored local is what it entered as ({@see slotView}).
                // Joined narrowed, `obj<Throwable>` ∪ `obj<I>` typed a raw
                // object pointer `cell` and get_debug_type() answered "float".
                $this->localTypes = $this->mergeLocals($savedSlots, $thenSlots);
                $this->narrowSlots = self::commonNarrowSlots($thenNs, $savedNs);
            }
            return Type::void();
        }
        $this->localTypes = $saved;
        $this->narrowSlots = $savedNs;
        $this->inferNode($node->else);
        $elseLocals = $this->localTypes;
        $elseNs = $this->narrowSlots;
        $thenSlots = $this->slotView($thenLocals, $thenNs, $elseNs);
        $elseSlots = $this->slotView($elseLocals, $elseNs, $thenNs);
        $elseDiv = $this->blockDiverges($node->else);
        /** @var array<string,Type> $agreed */
        $agreed = [];
        if (!$thenDiv && !$elseDiv) {
            $agreed = $this->unplantAgreedBoxBacks($node->then, $node->else, $thenSlots);
        }
        $this->planMergeShadow($node, $thenSlots, $elseSlots);
        if ($thenDiv && !$elseDiv)      { $this->localTypes = $elseLocals; }
        elseif ($elseDiv && !$thenDiv)  { $this->localTypes = $thenLocals; $this->narrowSlots = $thenNs; }
        else {
            $this->narrowSlots = self::commonNarrowSlots($thenNs, $elseNs);
            $this->localTypes = $this->mergeLocals($thenSlots, $elseSlots);
            // The slot leaves both arms raw now, whatever another merge of the
            // same name decided: `cellMergeLocals` is per NAME, not per merge.
            foreach ($agreed as $name => $t) {
                $this->localTypes[$name] = $t;
            }
        }
        return Type::void();
    }

    /**
     * Conservative while inference: type the body once against an
     * incoming snapshot, then union the post-body map with the
     * pre-loop map so locals reflect "may have entered". Loop
     * variants (a counter narrowing on each iteration) need a CFG +
     * fixed-point iteration, which lands in a later pass.
     */
    private function inferWhile(While_ $node): Type
    {
        $pre = $this->localTypes;
        $this->inferNode($node->cond);
        $saved = $this->localTypes;
        // The body runs with the loop condition holding — narrow from it (e.g.
        // `while ($n->kind === KIND_X) { … }` types `$n` as X inside). The merge
        // below unions back the un-narrowed pre-loop map, so it stays body-scoped.
        $this->narrowFromCond($node->cond);
        $this->pushJumpFrame(false);
        $this->inferNode($node->body);
        $this->joinContinues();
        $merged = $this->loopMerge($saved, $this->localTypes);
        if ($this->localTypesWidened($saved, $merged)) {
            $this->resetJumpFrame();
            $this->localTypes = $merged;
            $this->narrowFromCond($node->cond);
            $this->inferNode($node->body);
            $this->joinContinues();
            $merged = $this->loopMerge($saved, $this->localTypes);
        }
        // The back edge re-enters the CONDITION, so a store the condition makes
        // itself — `while (null !== ($i = next($i)))` — reaches its own reads
        // on the next pass. Inferred once against the pre-loop map, the read
        // stayed `int` while the slot held the `?int` cell, and the loop never
        // ended.
        $head = $this->loopMerge($pre, $merged);
        if ($this->localTypesWidened($pre, $head)) {
            $this->resetJumpFrame();
            $this->localTypes = $head;
            $this->inferNode($node->cond);
            $saved = $this->localTypes;
            $this->narrowFromCond($node->cond);
            $this->inferNode($node->body);
            $this->joinContinues();
            $merged = $this->loopMerge($saved, $this->localTypes);
        }
        $this->localTypes = $merged;
        $this->popJumpFrame();
        return Type::void();
    }

    private function inferCast(Cast $node): Type
    {
        $ot = $this->inferNode($node->operand);
        // `(object)$v` is a stdClass only for an array / scalar / null operand.
        // An object is ITSELF (its class), and a value classified at run time
        // (cell / erased / union) yields a CELL — the boxed object of whatever
        // class the tag dispatch found — never `obj<stdClass>`: that claim sent
        // `$q->n` on a cast `P` to the stdClass bag offset, which on `P` is its
        // first declared slot.
        if ($node->target === 'object') {
            $k = $ot->kind;
            if ($k === Type::KIND_OBJ) { $node->type = $ot; }
            elseif ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN
                || $k === Type::KIND_UNION || $k === Type::KIND_TYPEVAR) { $node->type = Type::cell(); }
            else { $node->type = Type::obj('stdClass'); }
        }
        return $node->type;
    }

    private function inferInstanceof(Instanceof_ $node): Type
    {
        $this->inferNode($node->operand);
        return $node->type;
    }

    /** A property read off an object type whose class declares no such property. */
    private function undeclaredPropRead(Node $n): bool
    {
        if ($n->kind !== Node::KIND_PROPERTY_ACCESS) { return false; }
        $pa = $n;
        $ot = $pa->object->type;
        if ($ot->kind !== Type::KIND_OBJ || $ot->class === null) { return false; }
        $cd = $this->classes[$ot->class] ?? null;
        // An interface has no ClassDef: nothing it names is a declared slot.
        return $cd === null || (!isset($cd->propertyTypes[$pa->property]) && !$cd->usesBag());
    }

    private function inferNullCoalesce(NullCoalesce_ $node): Type
    {
        $lt = $this->inferNode($node->left);
        // `$rec['k'] ?? d`: a NULL word is the whole point of the operator, so
        // the shape check must let it through and hand it to the fallback.
        if ($node->left->kind === Node::KIND_ARRAY_ACCESS && $node->left->shapeCheck === 1) {
            $node->left->shapeCheck = 2;
        }
        // The fallback runs only on a null left: its bindings meet the path
        // that skipped it.
        $skip = $this->localTypes;
        $rt = $this->inferNode($node->right);
        $this->localTypes = $this->joinArmLocals($skip, $skip, $skip, $skip, $this->localTypes);
        // `$a ?? throw …`: the fallback diverges (never), so the result is
        // simply the left's type — never the throw's void.
        if ($node->right->kind === Node::KIND_THROW) {
            $node->type = $lt;
            return $lt;
        }
        // `$a ?? $b` = `$a` when non-null, else `$b`. A null-typed left always
        // yields the fallback. An UNKNOWN-typed left carries no usable repr —
        // a `?string` local merges (null ∪ string) to unknown — so when the
        // fallback has a concrete repr, let IT drive the result type. Otherwise
        // the value rides as a raw i64 and renders as a number (and a string
        // key would store under an int slot). A null/unknown fallback keeps
        // the left's type (the historic behaviour).
        if ($lt->kind === Type::KIND_NULL) {
            $node->type = $rt;
        } elseif ($rt->kind === Type::KIND_NULL && $lt->isArray() && \Manticore\CompileArgs::$backend === 'native') {
            // `$a[$k] ?? null` over an array: natively `[]` is the null buffer, so php's null rides a cell (stdlib.md §15)
            $node->type = Type::cell();
        } elseif ($this->armArrayJoin($lt, $rt) !== null) {
            $node->type = $this->armArrayJoin($lt, $rt);
        } elseif ($lt->kind === Type::KIND_UNKNOWN && $this->undeclaredPropRead($node->left)) {
            // `$iface->p ?? d`: a property the receiver's type does not declare is read by the holder's
            // real slot and comes back as a tagged cell; the fallback must be boxed beside it.
            $node->type = Type::cell();
        } elseif ($lt->kind === Type::KIND_UNKNOWN
            && $rt->kind !== Type::KIND_NULL && $rt->kind !== Type::KIND_UNKNOWN) {
            $node->type = $rt;
        } elseif ($lt->kind === Type::KIND_OBJ && $rt->kind === Type::KIND_OBJ
            && ($lt->class ?? '') !== ($rt->class ?? '')) {
            // `$a ?? new Other`: either arm's class can come out, as for `?:`.
            $node->type = $this->objUnion([$lt, $rt]);
        } elseif ($lt->kind !== $rt->kind
            && ($this->isValueKind($lt) || $lt->kind === Type::KIND_CELL)
            && ($this->isValueKind($rt) || $rt->kind === Type::KIND_CELL)) {
            // Arms carry DIFFERENT concrete reprs (e.g. an int array element
            // `?? "default"` string, or a chained `?? (… ?? …)` cell): the result
            // rides as a tagged cell so a consumer (echo / var_dump) dispatches on
            // the arm actually taken. Without this a chosen string fallback's
            // pointer renders as an int (the missing-key `??` garbage) — the
            // array-access emit path already boxes both arms for a cell node.
            $node->type = $this->unifyToCell($lt, $rt);
        } elseif ($rt->kind === Type::KIND_NULL
            && ($node->left->kind === Node::KIND_ARRAY_ACCESS || $node->left->kind === Node::KIND_PROPERTY_ACCESS)
            && ($lt->kind === Type::KIND_INT || $lt->kind === Type::KIND_FLOAT
                || $lt->kind === Type::KIND_BOOL || $lt->kind === Type::KIND_UNKNOWN)) {
            // `$arr[$k] ?? null` / `$o->p ?? null`: the key (an unset or uninitialized property, one only some
            // subclasses declare) may be ABSENT. The emit path already
            // picks the null default by isset, but a raw-scalar result type would
            // coerce that null arm to 0 — colliding with a present 0 and defeating
            // `=== null` / var_dump. Ride a tagged cell so real null survives (a
            // present value boxes losslessly, unboxes on demand). Pointer-typed
            // lefts keep their type: a null pointer is already a sound 0.
            $node->type = Type::cell();
        } else {
            $node->type = $lt;
        }
        return $node->type;
    }

    private function inferIncDec(IncDec $node): Type
    {
        // `$s++` on a STRING local is Perl-style / numeric-string increment: the
        // slot rides a CELL (a numeric string → int/float; else the incremented
        // string) — pinned up front by scanLocalShapes so every use boxes/unboxes.
        if (isset($this->incStrLocals[$node->name])) {
            $this->localTypes[$node->name] = Type::cell();
            $node->type = Type::cell();
            return $node->type;
        }
        // A CELL local (`?int` from a call, mixed) stays a cell: its kind is a
        // run-time fact, and pinning it int made the emitter `sub` the tagged
        // word ({@see EmitLlvmExpr::emitIncDec}).
        $cur = $this->localTypes[$node->name] ?? null;
        // A float slot also keeps its kind: integer arithmetic would update its bit pattern.
        if ($cur !== null && ($cur->kind === Type::KIND_CELL || $cur->kind === Type::KIND_FLOAT)) {
            $node->type = $cur;
            return $cur;
        }
        // An Overloadable object: `++$n` is `$n + 1` (rewritten in InlineClosures::tryIncDec).
        if ($cur !== null && $this->operatorHookType($cur, $cur) !== null) {
            $node->type = $cur;
            return $cur;
        }
        // `$x++` reads + writes an int local; pin the slot to int — and the
        // NODE: an earlier inference round may have stamped it `cell` (`$j = $i`
        // with `$i` a key not yet narrowed), and the emitter reads the node. A
        // stale `cell` ran the raw int slot through the cell decrement, so
        // `for ($j = $i; $j >= 0; --$j)` stopped after one step.
        $this->localTypes[$node->name] = Type::int_();
        $node->type = Type::int_();
        return Type::int_();
    }

    /**
     * The join of two ARRAY arms of a conditional (ternary, `??`, `match`) that
     * agree on keyed-ness but not on the element representation —
     * `$c ? $this->cellMap : f()` with `f(): array<string, V>`. Taking one arm's
     * type claimed `assoc[string, cell]` over a buffer that may hold raw object
     * pointers. The result is a CELL-element array, and the emitter rebuilds
     * every concrete-element arm into a real cell buffer
     * ({@see EmitLlvmControl::armCoerce}), so the claim is the runtime truth.
     * Null when the arms agree, either element is unknown (no evidence), or the
     * keyed-ness differs (the key join is its own rule).
     *
     * Two KEYED arms on different key channels (`assoc[string, cell]` vs the
     * cell-keyed array a loop over `foreach ($m as $k => …)` builds) join their
     * keys to a CELL ({@see Type::joinKey}): taking the then-arm claimed string
     * keys over a buffer that may hold int ones, and left the arms two different
     * shapes, so the conditional stayed a borrow and its stored value dangled.
     */
    /** Two concrete element types that are not the same representation. */
    private function armElemsDisagree(?Type $a, ?Type $b): bool
    {
        if ($a === null || $b === null || $a->kind === Type::KIND_UNKNOWN || $b->kind === Type::KIND_UNKNOWN) { return false; }
        return $a->kind !== $b->kind || ($a->class ?? '') !== ($b->class ?? '');
    }

    private function armArrayJoin(Type $a, Type $b): ?Type
    {
        if (!$a->isArray() || !$b->isArray()) { return null; }
        $ak = $a->key;
        $bk = $b->key;
        if ($ak !== null && $bk !== null && $ak->kind !== $bk->kind
            && !$a->isShape() && !$b->isShape()) {
            $ae = $a->element;
            $be = $b->element;
            $el = $ae === null || $ae->kind === Type::KIND_UNKNOWN ? $be
                : ($be === null || $be->kind === Type::KIND_UNKNOWN ? $ae
                : ($ae->kind === $be->kind && ($ae->class ?? '') === ($be->class ?? '') ? $ae : Type::cell()));
            return Type::assoc(Type::joinKey($ak, $bk), $el ?? Type::unknown());
        }
        if ($a->isAssoc() !== $b->isAssoc()) { return null; }
        $ae = $a->element;
        $be = $b->element;
        if ($ae === null || $be === null) { return null; }
        if ($ae->kind === Type::KIND_UNKNOWN || $be->kind === Type::KIND_UNKNOWN) { return null; }
        // Two enums (or an enum beside a class) ride as ORDINALS: `$c ? E::cases() : F::cases()` read F's ordinals as
        // E's cases under the then-arm's type. Elements of distinct classes there are a cell, each arm boxing its own.
        $enumPair = $ae->kind === Type::KIND_OBJ && $be->kind === Type::KIND_OBJ && ($ae->class ?? '') !== ($be->class ?? '')
            && (isset($this->enums[$ae->class ?? '']) || isset($this->enums[$be->class ?? '']));
        if ($ae->kind === $be->kind && !$enumPair) { return null; }
        if ($a->isAssoc()) {
            $ak = $a->key;
            $bk = $b->key;
            if ($ak === null || $bk === null || $ak->kind !== $bk->kind) { return null; }
            return Type::assoc($ak, Type::cell());
        }
        return Type::vec(Type::cell());
    }

    private function inferTernary(Ternary $node): Type
    {
        $this->inferNode($node->cond);
        $saved = $this->localTypes;
        // Flow-typing across the arms (short-circuit): the then-arm evaluates only
        // when `cond` holds, the else-arm only when it doesn't. This also narrows
        // the second conjunct of `A && B` (lowered to `Ternary(A, !!B, false)`),
        // so `A === ($x->kind===KIND_X)` types `$x` inside B. The join below
        // meets the arms, so no narrowing leaks past the ternary.
        if ($node->then !== null) {
            $this->narrowFromCond($node->cond);
            $thenIn = $this->localTypes;
            $t = $this->inferNode($node->then);
        } else {
            $thenIn = $saved;
            $t = $node->cond->type;
        }
        $thenLocals = $this->localTypes;
        $this->localTypes = $saved;
        $this->narrowFromNegatedCond($node->cond);
        $elseIn = $this->localTypes;
        $e = $this->inferNode($node->else_);
        $this->localTypes = $this->joinArmLocals($saved, $thenIn, $thenLocals, $elseIn, $this->localTypes);
        // A `throw`-expression arm is `never` — it yields no value, so the
        // result type is entirely the sibling arm's (`cond ? v : throw …`).
        if ($node->then !== null && $node->then->kind === Node::KIND_THROW) {
            $node->type = $e;
            return $e;
        }
        if ($node->else_->kind === Node::KIND_THROW) {
            $node->type = $t;
            return $t;
        }
        if ($this->erasedJoinBoxes($t, $e)) {
            $node->type = Type::cell();
            return $node->type;
        }
        // A nullsafe desugar (`$o?->prop`) pairs its null arm with the value
        // branch as a NULLABLE cell so the null case renders as NULL (not the
        // value type's zero); emitTernary boxes the value branch. A PLAIN ternary
        // keeps the historical "null arm takes the other branch's type" (a
        // broad flip perturbs the self-host — clone lowering regressed).
        if ($t->kind === Type::KIND_NULL) {
            $node->type = ($node->nullable || $this->scalarNullArm($e)) ? $this->nullableOf($e) : $e;
        } elseif ($e->kind === Type::KIND_NULL) {
            $node->type = ($node->nullable || $this->scalarNullArm($t)) ? $this->nullableOf($t) : $t;
        }
        elseif (($t->kind === Type::KIND_OBJ || $t->kind === Type::KIND_UNION)
            && ($e->kind === Type::KIND_OBJ || $e->kind === Type::KIND_UNION)) {
            // Object arms (`cond ? new B : new C`, or one side already a union) →
            // a static `B|C` union, so the method-call site dispatches on the
            // runtime class_id instead of binding to the then-branch's class. A
            // single shared class collapses back to `obj<…>` in Type::union.
            $node->type = $this->objUnion([$t, $e]);
        }
        // `$c ? [] : [$x]` — an EMPTY array literal carries NO element type, so
        // the sibling arm's type is the whole answer. The `$t->kind === $e->kind`
        // join below would take the then-arm's `vec[unknown]` and erase the
        // element for every consumer; worse, the arms then read as two different
        // SHAPES, so {@see CondOwn::armsCoverable} calls the conditional
        // uncoverable and {@see Passes\EmitLlvmModule::emitReturn} adds a BORROW
        // +1 on top of the fresh literal's own — one array leaked per call, on
        // `children()`, the hottest method in the compiler (46431 leaked blocks
        // in a single file's front-end run). The same function written with a
        // statement `if` never leaked, because each arm is then its own return.
        elseif ($t->isArray() && $e->isArray()
            && \Compile\Mir\CondOwn::isEmptyArrayLit($node->then)) { $node->type = $e; }
        elseif ($t->isArray() && $e->isArray()
            && \Compile\Mir\CondOwn::isEmptyArrayLit($node->else_)) { $node->type = $t; }
        // Two arrays that disagree on KEYED-ness: the then-arm cannot answer
        // for both. A vec's absent key is INT keys, so `$c ? ["x" => "1"] :
        // ["2"]` typed the int arm's key as a string and its foreach printed
        // `=2` for key 0. Join them — {@see Type::unionWith} lifts the channel
        // to a self-describing CELL key. Two concrete elements that disagree
        // (`vec[int]` beside an int-keyed `vec[cell]` from an erased call) are a
        // CELL element, as {@see armArrayJoin} answers: the element union is
        // `unknown`, which a later join with `vec[int]` defers to, reading the
        // cell buffer as raw ints. armCoerce cellifies the concrete arm.
        elseif ($t->isArray() && $e->isArray()
            && ($t->key !== null) !== ($e->key !== null)) {
            $u = $t->unionWith($e);
            $node->type = $u->key !== null && $u->element !== null && $u->element->kind === Type::KIND_UNKNOWN
                && $this->armElemsDisagree($t->element, $e->element)
                ? Type::assoc($u->key, Type::cell()) : $u;
        }
        // One arm's elements cells, the other's a typed class (DateCaster's `$f ? $p : $p + $a` over an erased `$a`):
        // cells, as the typed arm can be boxed into and the cell one cannot be read as the other's class.
        elseif ($t->isArray() && $e->isArray() && $t->element !== null && $e->element !== null
            && ($t->element->kind === Type::KIND_CELL) !== ($e->element->kind === Type::KIND_CELL)
            && $t->element->kind !== Type::KIND_UNKNOWN && $e->element->kind !== Type::KIND_UNKNOWN) {
            $node->type = $t->key === null && $e->key === null ? Type::vec(Type::cell())
                : Type::assoc($t->key !== null && $e->key !== null && $t->key->kind === $e->key->kind ? $t->key : Type::cell(), Type::cell());
        }
        elseif ($this->armArrayJoin($t, $e) !== null) { $node->type = $this->armArrayJoin($t, $e); }
        elseif ($t->kind === $e->kind)        { $node->type = $t; }
        elseif (($t->kind === Type::KIND_OBJ || $t->kind === Type::KIND_UNION)
            && $e->kind === Type::KIND_UNKNOWN) {
            // One arm is a concrete object, the sibling is still UNKNOWN — the
            // "not inferred yet" BOTTOM of the lattice, not "could be anything".
            // Defer to the known pointer. This is what breaks the self-referential
            // accumulator `$acc = $acc === null ? $x : $acc->merge($x)`: round 1 the
            // else-arm (receiver still unknown) types unknown, so without this the
            // join is unknown, `nullLoopLocals` re-seeds `acc` unknown, and the
            // fixpoint sticks. Seeding obj<Bag> here lets round 2 resolve `merge()`
            // to its declared `: Bag` and both arms become OBJ (the branch above).
            // An object rides the slot raw, same repr as an unknown i64 — no boxing.
            $node->type = $t;
        }
        elseif (($e->kind === Type::KIND_OBJ || $e->kind === Type::KIND_UNION)
            && $t->kind === Type::KIND_UNKNOWN) {
            $node->type = $e;
        }
        elseif ($t->kind === Type::KIND_CELL || $e->kind === Type::KIND_CELL) {
            // Heterogeneous branches where one side is a NaN-boxed cell
            // (e.g. `isset($m["k"]) ? $m["k"] : []` over a json_decode value).
            // Unify on the cell — the universal tagged repr — and let
            // emitTernary box the other branch. Without this the result types
            // `unknown` and the two branches store INCOMPATIBLE reprs (boxed
            // cell vs raw array ptr): a later `foreach`/echo reads one as the
            // other and faults. int|float → a numeric cell (arith can promote).
            $node->type = $this->unifyToCell($t, $e);
        }
        elseif (($this->isValueKind($t) && $this->isValueKind($e)) || $this->objUnionBesideValue($t, $e)) {
            // Distinct concrete value branches (`$b ? 3 : 2.5` = int|float,
            // int|string, obj|int, …): unify on a NaN-boxed cell so the value
            // carries its runtime tag; emitTernary boxes both branches. Without
            // this the result types `unknown` and e.g. the float rides as a raw
            // i64 → echo renders 0. A numeric (int|float) union stays arith-able.
            $node->type = $this->unifyToCell($t, $e);
        }
        elseif (($t->kind === Type::KIND_CLOSURE && $this->isValueKind($e)) || ($e->kind === Type::KIND_CLOSURE && $this->isValueKind($t))) {
            // a Closure value beside a closure literal's object or another value (`$rev ? static fn … : $sort(...)`):
            // a cell, which carries a closure as the object it is; `unknown` has no representation
            $node->type = Type::cell();
        }
        else { $node->type = Type::unknown(); }
        return $node->type;
    }

    private function inferForeach(Foreach_ $node): Type
    {
        $at = $this->inferNode($node->array);
        $elem = Type::unknown();
        $keyT = Type::int_();
        if ($at->isGenerator()) {
            // `foreach ($gen as $k => $v)`: $v is the yielded value type,
            // $k the yielded key type (explicit) or the auto-int default.
            if ($at->element !== null) { $elem = $at->element; }
            if ($at->key !== null) { $keyT = $at->key; }
        } elseif ($at->isAssoc()
            || ($at->isArray() && $at->key !== null && $at->key->kind === Type::KIND_CELL)) {
            // Use the assoc's actual key type — a cell-keyed assoc (dynamic
            // int-or-string keys, incl. a MIXED literal-key array) yields a
            // tagged-cell key, not a string. `isAssoc()` is string-key-only, so
            // the cell-key case is matched explicitly (else keyT defaults to int
            // and the cell key prints as a raw integer).
            $keyT = $at->key ?? Type::string_();
            if ($at->element !== null) { $elem = $at->element; }
        } elseif ($at->isVec()) {
            if ($at->element !== null) { $elem = $at->element; }
        } elseif ($at->kind === Type::KIND_OBJ && ($at->class ?? '') !== ''
            && ($at->class ?? '') !== 'Generator') {
            // foreach over a Traversable object: drive its Iterator protocol.
            // An IteratorAggregate yields its getIterator() result's class.
            $cls = $at->class;
            if ($this->classImplementsT($cls, 'IteratorAggregate')
                && !$this->classImplementsT($cls, 'Iterator')) {
                $node->iterAggregate = true;
                $giCls = $this->resolveMethodClass($cls, 'getIterator');
                $giRet = $giCls !== '' ? ($this->sigs[$giCls . '__getIterator'] ?? null) : null;
                $node->iterClass = ($giRet !== null && $giRet->class !== null) ? $giRet->class : 'Iterator';
            } elseif ($this->classImplementsT($cls, 'Iterator')
                || $this->classImplementsT($cls, 'Traversable')) {
                $node->iterClass = $cls;
            }
            if ($node->iterClass !== '') {
                // value/key types = the iterator's current()/key() return types.
                // An interface iterClass (e.g. getIterator(): Iterator) has no
                // ClassDef — fall back to any implementer's sig.
                $ic = $node->iterClass;
                if (!isset($this->classes[$ic])) {
                    // An interface iterClass is driven by runtime classification
                    // ({@see EmitLlvmControl::iterProtoStep}), whose current/key
                    // steps answer TAGGED cells whatever the implementers
                    // return: typed from an implementer's narrowed `int`, the
                    // loop variables printed the tag bits.
                    $elem = Type::cell();
                    $keyT = Type::cell();
                } else {
                    $elem = $this->iterMethodReturn($ic, 'current', $elem);
                    $keyT = $this->iterMethodReturn($ic, 'key', $keyT);
                }
            }
            // A SplFixedArray bound to a class, walked over the native buffer:
            // each element is that class's pointer, so the loop variable is the
            // class and `$token->…` is direct. Every condition here is one the
            // emitter's buffer loop needs ({@see EmitLlvmHmap::emitForeachDs}).
            $node->fixedBuf = false;
            if ($node->iterAggregate && !$node->byRef && $elem->kind === Type::KIND_CELL
                && isset($this->classes[$cls]) && $this->classImplementsT($cls, 'SplFixedArray')
                && $this->fixedArrayIterPlain($cls) && !$this->containsYield($node->body)) {
                $bound = $this->genericReturnType($cls, 'offsetGet', $at);
                if ($bound !== null && $bound->kind === Type::KIND_OBJ && ($bound->class ?? '') !== ''
                    && !isset($this->enums[$bound->class])) {
                    $elem = $bound;
                    $node->fixedBuf = true;
                }
            }
            // A typed array bound to a #[TypeDef] (`UInt16Array<Kind>`): the
            // iterator hands back the carrier in a cell, and the loop variable is
            // the TypeDef — the emitter unboxes the carrier at the step.
            if ($node->iterAggregate && !$node->byRef && $elem->kind === Type::KIND_CELL
                && isset($this->classes[$cls]) && $this->classImplementsT($cls, 'Manticore\\Ds\\TypedArray')) {
                // A reified binding is its own class: its offsetGet already returns the bound type.
                $ogCls = $this->resolveMethodClass($cls, 'offsetGet');
                $bound = $this->genericReturnType($cls, 'offsetGet', $at) ?? ($ogCls !== '' ? ($this->sigs[$ogCls . '__offsetGet'] ?? null) : null);
                if ($bound !== null && $bound->typeDefClass() !== null) { $elem = $bound; }
            }
            if ($node->iterClass === '' && !$node->byRef) {
                // A plain object walks its properties, as get_object_vars()
                // hands them ({@see EmitLlvmControl::emitForeach}).
                $elem = Type::cell();
                $keyT = Type::cell();
            }
            $node->iterValueType = $node->iterClass !== '' ? $elem : null;
            $node->iterKeyType = $node->iterClass !== '' ? $keyT : null;
        }
        // A GENERATOR yields keys of any type — `yield "a" => 1` beside an
        // auto-incrementing int — so the key rides a tagged cell, boxed at the
        // yield ({@see EmitLlvmGenerator}). Typed int (the old default) a string
        // key came back as its raw POINTER and printed as a large integer.
        if ($at->kind === Type::KIND_OBJ && ($at->class ?? '') === 'Generator') {
            $keyT = Type::cell();
            // `current`@16 holds a SHALLOW-boxed cell ({@see
            // EmitLlvmGenerator::emitYield}) and each consumer unboxes to the
            // channel it declares, so a KNOWN element type round-trips exactly.
            // When it is not known — a bare `Generator` hint carries no element,
            // as `function sum(Generator $g)` — the honest type is CELL, not
            // unknown: the producer boxed, so an unknown-typed value var would
            // hand `$t + $v` the tag bits. cell routes it through the tagged
            // paths, which is what the slot really holds.
            // ⚠ The producer and every consumer are one unit. Do not un-box the
            // yield without moving all of them.
            if ($elem->kind === Type::KIND_UNKNOWN) { $elem = Type::cell(); }
        }
        // Iterating a `mixed` (tagged cell) that holds an array: both the
        // value AND the key come back as tagged cells (a cell array's key is
        // int-OR-string at runtime, so it can't ride a raw i64 carrier).
        if ($at->kind === Type::KIND_CELL) {
            $elem = Type::cell();
            $keyT = Type::cell();
        } elseif ($at->kind === Type::KIND_UNKNOWN) {
            // An erased / bare-`array` source could be a packed vec OR a hashed
            // map at runtime — its key is int-OR-string. Type the KEY as a cell
            // (emitted via __mir_array_key_cell_at, NaN-boxed) so a downstream
            // `$out[$k] = …` dispatches int/string by tag (set_cell) instead of
            // misreading a string-key pointer as an int. The VALUE is a cell too,
            // decoded by the buffer's hint at the read ({@see inferArrayAccess}).
            $keyT = Type::cell();
            $elem = Type::cell();
        }
        // The same for a typed-but-erased element (`vec[unknown]`, a bare
        // `array` param): the loop variable is a decoded cell, never the raw word.
        if ($at->isArray() && $elem->kind === Type::KIND_UNKNOWN) {
            $elem = Type::cell();
        }
        // An erased-element array (vec[cell] / vec[unknown] / cell-valued assoc)
        // may carry DYNAMIC int-OR-string keys at runtime — e.g. one built via a
        // cell-keyed `$o[$k] = …` over a bare-array foreach, which stays
        // statically `mixed[]` / erased even though it holds string keys. Its
        // foreach key must ride a tagged cell (key_cell_at), else the vec int-key
        // path reads a string-key pointer as a raw int. For a genuinely packed
        // list the key is 0..n and key_cell_at returns box_int(i) — still correct.
        if ($at->isVec()
            && ($elem->kind === Type::KIND_CELL || $elem->kind === Type::KIND_UNKNOWN)) {
            $keyT = Type::cell();
        }
        // …and say it DIRECTLY when the array's KEY type already is a cell. A
        // cell-keyed assoc (`$o[$k] = …` over an erased foreach key) reports
        // isVec(), since isAssoc() is string-key-only — so the element test
        // above was standing in for the key, and it only agreed while an erased
        // key implied an erased element. The moment the element narrowed to a
        // concrete int, the key silently took the vec path and every string key
        // came back as its pointer read as an integer (`4364574184=10`).
        // A STRING-keyed array holds int keys too: php canonicalises a numeric
        // string key to an int at the store (`$m["11"]` is `$m[11]`), so a key
        // READ back is int|string — a tagged cell, whatever the static key type
        // says. Typed string, the loop rendered every int key into a minted,
        // unowned string (`is_string($k)` folded true, and the strings leaked).
        if ($at->isArray() && $at->key !== null
            && ($at->key->kind === Type::KIND_CELL || $at->key->kind === Type::KIND_STRING)) {
            $keyT = Type::cell();
        }
        // `foreach ($a as &$v)` over CELL elements: the loop writes `$v`'s slot
        // back into the element word at every step, so the slot IS the element's
        // representation for the whole loop — every store boxes, like a local a
        // loop re-kinds. Only the scalar merge box-backs covered it: `$v = static
        // fn (…) => $v(…)` (php-cs-fixer FixerConfigurationResolver wrapping
        // invokable allowed values) wrote a raw closure pointer into a cell array.
        if ($node->byRef && $at->isArray() && $elem->kind === Type::KIND_CELL) {
            $this->cellLoopLocals[$node->valueVar] = true;
        }
        // A name a loop re-kinds ({@see loopMerge}) is a cell for the whole
        // function, but a foreach BINDING is no store: the body reads the raw
        // element, and the slot left the loop raw while every read past it
        // dispatched by tag — `foreach (['x'] as $v) {} foreach ($objs as $v) {}
        // var_dump($v);` printed a string pointer as a float. Box it back on
        // every path out of the body, as an if/else merge does
        // ({@see planMergeShadow}) — only for a name read somewhere no loop
        // rebinds it first.
        // A box-back of the binding before a jump out of this loop — this
        // plant's, or an if/else merge's ahead of its arm's break — is the
        // slot the loop exits in, whichever run planted it.
        /** @var array<string, bool> $exitNames */
        $exitNames = $this->loopExitNames;
        if (!$node->byRef) { $exitNames[$node->valueVar] = true; }
        // The same for a name that ENTERS the loop a cell, and for the KEY
        // binding: the loop merge keeps the entry's cell, so the slot must leave
        // the body one — `$k = $m[1]; foreach ($h as $k => $x) {} $t = 1 + $k;`
        // read the raw key's string pointer by tag.
        if (!$node->byRef && $at->isArray() && $this->bindingExitsCell($node->valueVar)
            && self::bindBoxesByTag($elem, $this->enums) && $this->inferFnBody !== null
            && self::readsOutsideBinders($this->inferFnBody, $node->valueVar) > 0) {
            $this->plantBoxBack($node->body, $node->valueVar, $elem);
            $this->boxBackBeforeJumps($node->body, $node->valueVar, $elem, 0);
        }
        $kv = $node->keyVar;
        // The KEY binding exits the loop like the value binding does, in EVERY
        // run: the plant below is sticky, but the condition that planted it is
        // not (a later run can see the name enter the loop raw). Without the
        // mark such a run took an if/else's box-back pair ahead of a `continue`
        // back out ({@see unplantAgreedBoxBacks}) while the plant's other
        // box-backs still typed every later read a cell — a raw string key read
        // by tag, and `$clean[$cname]` keyed by the string's ADDRESS.
        if ($kv !== null && !$node->byRef) { $exitNames[$kv] = true; }
        if ($kv !== null && $kv !== $node->valueVar && $at->isArray() && $this->bindingExitsCell($kv)
            && self::bindBoxesByTag($keyT, $this->enums) && $this->inferFnBody !== null
            && self::readsOutsideBinders($this->inferFnBody, $kv) > 0) {
            $exitNames[$kv] = true;
            $this->plantBoxBack($node->body, $kv, $keyT);
            $this->boxBackBeforeJumps($node->body, $kv, $keyT, 0);
        }
        $outerExitNames = $this->loopExitNames;
        $this->loopExitNames = $exitNames;
        unset($this->narrowSlots[$node->valueVar]);
        if ($node->keyVar !== null) { unset($this->narrowSlots[$node->keyVar]); }
        $saved = $this->localTypes;
        $this->localTypes[$node->valueVar] = $elem;
        if ($node->keyVar !== null) { $this->localTypes[$node->keyVar] = $keyT; }
        $this->pushJumpFrame(false);
        $this->inferNode($node->body);
        $this->joinContinues();
        $merged = $this->loopMerge($saved, $this->localTypes);
        if ($this->localTypesWidened($saved, $merged)) {
            $this->resetJumpFrame();
            $this->localTypes = $merged;
            $this->localTypes[$node->valueVar] = $elem;
            if ($node->keyVar !== null) { $this->localTypes[$node->keyVar] = $keyT; }
            $this->inferNode($node->body);
            $this->joinContinues();
            $merged = $this->loopMerge($saved, $this->localTypes);
        }
        $this->localTypes = $merged;
        $this->popJumpFrame();
        $this->loopExitNames = $outerExitNames;
        return Type::void();
    }

    private function inferSwitch(Switch_ $node): Type
    {
        $this->inferNode($node->subject);
        $saved = $this->localTypes;
        // An arm is entered by the jump from the subject AND, when the arm
        // above does not end in a jump, by falling through it; control leaves
        // by any arm that does not return/throw, or past every case when there
        // is no `default`. A name those paths re-kind is joined like a loop's.
        $prev = null;
        $exit = null;
        $hasDefault = false;
        $this->pushJumpFrame(true);
        foreach ($node->arms as $arm) {
            if ($arm->value === null) { $hasDefault = true; }
            $this->localTypes = $prev === null ? $saved : $this->joinLocals($saved, $prev);
            if ($arm->value !== null) { $this->inferNode($arm->value); }
            foreach ($arm->body as $s) { $this->inferNode($s); }
            $n = \count($arm->body);
            $prev = $n > 0 && $this->armTerminates($arm->body[$n - 1]) ? null : $this->localTypes;
            if (!self::stmtsDiverge($arm->body)) {
                $exit = $exit === null ? $this->localTypes : $this->joinLocals($exit, $this->localTypes);
            }
        }
        if (!$hasDefault || $exit === null) {
            $exit = $exit === null ? $saved : $this->joinLocals($saved, $exit);
        }
        $this->localTypes = $exit;
        $this->popJumpFrame();
        return Type::void();
    }

    /** A switch arm's last statement leaves the arm: break, continue, return, throw. */
    private function armTerminates(Node $last): bool
    {
        $k = $last->kind;
        return $k === Node::KIND_BREAK || $k === Node::KIND_CONTINUE || $this->blockDiverges($last);
    }

    private function inferMatch(Match_ $node): Type
    {
        $this->inferNode($node->subject);
        $result = Type::unknown();
        $first = true;
        // The arms are ALTERNATIVE paths: each is entered after the conditions
        // tested so far, and the value leaves by whichever ran. A `throw` arm
        // (and the unhandled-match error) never reaches the join.
        $condState = $this->localTypes;
        $exit = null;
        $resultEmpty = false;
        $sawVoid = false;
        foreach ($node->arms as $arm) {
            $this->localTypes = $condState;
            $conds = $arm->conds;
            if ($conds !== null) {
                foreach ($conds as $c) { $this->inferNode($c); }
            }
            $condState = $this->localTypes;
            // `match (true) { $x instanceof C => … }`: the arm runs only when its condition holds, so it narrows as an `if` does
            $narrowArm = $conds !== null && \count($conds) === 1 && $node->subject instanceof \Compile\Mir\BoolConst && $node->subject->value;
            if ($narrowArm) {
                $armNs = $this->narrowSlots;
                $this->narrowFromCond($conds[0]);
                $armIn = $this->localTypes;
            }
            $bt = $this->inferNode($arm->body);
            if ($narrowArm) {
                $this->localTypes = $this->joinArmLocals($condState, $armIn, $this->localTypes, $condState, $condState);
                $this->narrowSlots = $armNs;
            }
            if ($arm->body->kind !== Node::KIND_THROW) {
                $exit = $exit === null ? $this->localTypes : $this->joinLocals($exit, $this->localTypes);
            } else {
                // Nor does its (void) type: joined in, it erased every sibling arm
                // to `unknown` and `echo match (…) { => "s", default => throw … }`
                // printed the string's address.
                continue;
            }
            // a `void` arm (`@return never` over a native `void`, ObjectHelpers::strictStaticCall) yields no value: its siblings type the match
            if ($bt->kind === Type::KIND_VOID) { $sawVoid = true; continue; }
            $arrJoin = $first ? null : $this->armArrayJoin($result, $bt);
            $emptyArm = $bt->isArray() && \Compile\Mir\CondOwn::isEmptyArrayLit($arm->body);
            if ($first) { $result = $bt; $first = false; $resultEmpty = $emptyArm; }
            // an EMPTY array literal carries no element type: the sibling arm answers (as a ternary's)
            elseif ($resultEmpty && $bt->isArray()) { $result = $bt; $resultEmpty = $emptyArm; }
            elseif ($emptyArm && $result->isArray()) { /* keep */ }
            elseif ($arrJoin !== null) { $result = $arrJoin; }
            // object arms of different classes: a static union, as a ternary does
            elseif (($result->kind === Type::KIND_OBJ || $result->kind === Type::KIND_UNION)
                && ($bt->kind === Type::KIND_OBJ || $bt->kind === Type::KIND_UNION)) {
                $result = $this->objUnion([$result, $bt]);
            }
            elseif ($result->kind === $bt->kind) { /* keep */ }
            elseif ($result->kind === Type::KIND_CELL || $bt->kind === Type::KIND_CELL
                || ($this->isValueKind($result) && $this->isValueKind($bt)) || $this->objUnionBesideValue($result, $bt)) {
                // Heterogeneous concrete arms (`match(...) { => "s", => 1.5, => $n }`
                // = string|float|int): unify on a NaN-boxed cell so each arm
                // carries its runtime tag; emitMatch boxes every arm. An all-
                // numeric (int|float) match stays a numeric cell (arith-able).
                $result = $this->unifyToCell($result, $bt);
            }
            elseif ($this->erasedJoinBoxes($result, $bt)) { $result = Type::cell(); }
            // A `null` arm beside a value arm (`0 => null, 1 => "7"`): a nullable
            // cell, as a ternary pairs them — `unknown` returned every arm as a
            // raw word through a `mixed` return.
            elseif ($result->kind === Type::KIND_NULL && $this->isValueKind($bt)) {
                $result = $this->nullableOf($bt);
            }
            elseif ($bt->kind === Type::KIND_NULL && $this->isValueKind($result)) {
                $result = $this->nullableOf($result);
            }
            // a `callable` arm beside a `null` one stays callable, as a ternary pairs them (null is the empty callable)
            elseif ($result->kind === Type::KIND_NULL && $bt->kind === Type::KIND_CLOSURE) { $result = $bt; }
            elseif ($bt->kind === Type::KIND_NULL && $result->kind === Type::KIND_CLOSURE) { /* keep */ }
            // an object arm beside a `null` one: the object type, whose null is the 0 word — as a plain ternary pairs them
            // (`default => null` of PhpConfigReferenceDumpPass::getConfiguration)
            elseif ($result->kind === Type::KIND_NULL && ($bt->kind === Type::KIND_OBJ || $bt->kind === Type::KIND_UNION) && !isset($this->enums[$bt->class ?? ''])) { $result = $bt; }
            elseif ($bt->kind === Type::KIND_NULL && ($result->kind === Type::KIND_OBJ || $result->kind === Type::KIND_UNION) && !isset($this->enums[$result->class ?? ''])) { /* keep */ }
            else { $result = Type::unknown(); }
        }
        $this->localTypes = $exit ?? $condState;
        if ($first && $sawVoid) { $result = Type::void(); }
        $node->type = $result;
        return $result;
    }

    /**
     * `for` — the back-edge merge is {@see loopMerge} (NOT the plain if/else
     * mergeLocals): a local the body re-kinds must widen numerically or promote
     * to a cell, and the body is re-inferred under the widened map so the reads
     * INSIDE it (which see the previous iteration's value) are typed on the
     * merged slot, not on the pre-loop one. Same discipline as inferForeach.
     */
    private function inferFor(For_ $node): Type
    {
        if ($node->init !== null) { $this->inferNode($node->init); }
        $pre = $this->localTypes;
        if ($node->cond !== null) { $this->inferNode($node->cond); }
        $saved = $this->localTypes;
        $this->pushJumpFrame(false);
        $this->inferNode($node->body);
        $this->joinContinues();
        if ($node->step !== null) { $this->inferNode($node->step); }
        $merged = $this->loopMerge($saved, $this->localTypes);
        // The back edge re-enters the condition too ({@see inferWhile}).
        if ($this->localTypesWidened($saved, $merged) || $this->localTypesWidened($pre, $this->loopMerge($pre, $merged))) {
            $this->resetJumpFrame();
            $this->localTypes = $this->loopMerge($pre, $merged);
            if ($node->cond !== null) { $this->inferNode($node->cond); }
            $saved = $this->loopMerge($saved, $this->localTypes);
            $this->inferNode($node->body);
            $this->joinContinues();
            if ($node->step !== null) { $this->inferNode($node->step); }
            $merged = $this->loopMerge($saved, $this->localTypes);
        }
        $this->localTypes = $merged;
        $this->popJumpFrame();
        return Type::void();
    }

    private function inferDoWhile(DoWhile_ $node): Type
    {
        $saved = $this->localTypes;
        $this->pushJumpFrame(false);
        $this->inferNode($node->body);
        $this->joinContinues();
        $this->inferNode($node->cond);
        $merged = $this->loopMerge($saved, $this->localTypes);
        if ($this->localTypesWidened($saved, $merged)) {
            $this->resetJumpFrame();
            $this->localTypes = $merged;
            $this->inferNode($node->body);
            $this->joinContinues();
            $this->inferNode($node->cond);
            $merged = $this->loopMerge($saved, $this->localTypes);
        }
        $this->localTypes = $merged;
        $this->popJumpFrame();
        return Type::void();
    }

    /**
     * Array literal — classify by element shape:
     *   - all positional, homogeneous element type → `vec[T]`.
     *   - all positional, mixed types              → `vec[unknown]`.
     *   - any keyed element                        → `assoc[K, V]`
     *     where K is the union of all keys' types (string or int)
     *     and V is the union of all value types.
     *   - empty literal                            → `vec[unknown]`.
     */
    private function inferSpread(Spread_ $node): Type
    {
        $node->type = $this->inferNode($node->operand);
        return $node->type;
    }

    private function inferArrayLit(ArrayLit $node): Type
    {
        $hasKey = false;
        $keyType = null;
        $valType = null;
        $first = true;
        $concreteKinds = [];
        $subArrElemKinds = [];   // distinct concrete element kinds of array-typed values
        $allStrConstKeys = true; // every element keyed by a string literal → record
        $recordFields = [];      // string key → value Type (insertion order)
        $keyKinds = [];          // distinct key KINDS, keyless counting as int
        $erasedSpread = false;   // a spread whose source element is unknown
        foreach ($node->elements as $el) {
            if ($el->key !== null) {
                $hasKey = true;
                $kt = $this->inferNode($el->key);
                $el->key = $this->normalizedArrayKey($el->key, true);
                $kt = $el->key->type;
                // keyType tracks the first KEYED element, not the first element
                // overall — a leading keyless spread (`[...$a, "x"=>1]`) leaves
                // keyType null when the first real key arrives.
                $keyType = $keyType === null ? $kt : $keyType->unionWith($kt);
                $keyKinds[$kt->kind] = true;
                if ($el->key->kind !== Node::KIND_STRING_CONST) { $allStrConstKeys = false; }
            } else {
                $allStrConstKeys = false;
                // A keyless entry takes the next implicit INT key, so it counts
                // toward key-kind heterogeneity exactly like an explicit int key.
                $keyKinds[Type::KIND_INT] = true;
            }
            // A spread element contributes its source's element type.
            $vt = $this->inferNode($el->value);
            if ($el->value->kind === Node::KIND_SPREAD) {
                $st = $el->value->type;
                $vt = $st->element !== null ? $st->element : Type::unknown();
                // An array that rides a CELL was boxed element by element on
                // its way in, so what it spreads are cells — not words of no
                // known kind, which left `[1, ...$mixed]` a vec[unknown] that
                // stored the 1 raw beside tagged words.
                if ($st->kind === Type::KIND_CELL) { $vt = Type::cell(); }
                // A Traversable operand is drained into cells
                // ({@see EmitLlvm::emitArraySpreadUnified}).
                if ($st->kind === Type::KIND_OBJ) { $vt = Type::cell(); }
                if ($vt->kind === Type::KIND_UNKNOWN) { $erasedSpread = true; }
            }
            if ($vt->kind !== Type::KIND_UNKNOWN) { $concreteKinds[$vt->kind] = true; }
            if ($vt->isArray() && $vt->element !== null
                && $vt->element->kind !== Type::KIND_UNKNOWN) {
                $subArrElemKinds[$vt->element->kind] = true;
            }
            if ($allStrConstKeys && $el->key !== null
                && $el->key->kind === Node::KIND_STRING_CONST) {
                $recordFields[Type::shapeKey($el->key->value)] = $vt;
            }
            // A literal of distinct closures (each obj<__closure_N>) must keep a
            // dispatchable KIND_CLOSURE element, not collapse to unknown→cell that
            // box_object's the struct — the invoke can't unbox that (an array of
            // >=2 closures would crash). Narrow to the array-literal join only;
            // the general unionWith stays untouched (closures elsewhere keep their
            // per-closure class for known-dispatch / generator paths).
            if ($first) {
                $valType = $vt;
            } elseif (Type::isClosureLike($valType) && Type::isClosureLike($vt)) {
                $valType = Type::closure();
            } else {
                $valType = $this->unionTypes($valType, $vt);
            }
            $first = false;
        }
        // Values are ARRAYS whose element kinds DIFFER (e.g. vec[int] and
        // assoc[string,string]) — the merge erased the element to unknown, so a
        // shallow box would leak a raw string sub-element when the array is later
        // read as mixed (var_dump / print_r). Type the outer element CELL so each
        // sub-array is deep-boxed individually at its store with its own type.
        $hetSubArrays = \count($subArrElemKinds) >= 2;
        // A NULL element beside a concrete non-null one (`["k"=>null, "j"=>"x"]`)
        // must ride a CELL element: `unionTypes(null, string)` collapses to a bare
        // `string`, dropping the null-ness, so the null would store as a raw ptr 0
        // read back as float(0)/garbage. A LOCAL is rescued by the local-element
        // scan, but a literal stored straight into a cell prop is not. (All-null →
        // $vt is KIND_NULL, cell-ified below; homogeneous non-null is unaffected.)
        $hasNullMix = isset($concreteKinds[Type::KIND_NULL]) && \count($concreteKinds) >= 2;
        if ($first) {
            $node->type = Type::vec(Type::unknown());
            return $node->type;
        }
        if ($hasKey) {
            // Heterogeneous values (mixed → unknown) become NaN-boxed
            // cells so each entry carries its own runtime type tag.
            $vt = $valType ?? Type::unknown();
            if ($vt->kind === Type::KIND_UNKNOWN) { $vt = Type::cell(); }
            elseif ($vt->kind === Type::KIND_NULL) { $vt = Type::cell(); }
            elseif ($hasNullMix) { $vt = Type::cell(); }
            elseif ($hetSubArrays && $vt->isArray()) { $vt = Type::cell(); }
            // All keys are string literals and the element shape is regular
            // (no het-sub-array / null-mix cell coercion) → a RECORD: same assoc
            // repr ({@see Type::record} recomputes the same element), plus the
            // per-field types so a consumer (json_encode) can specialize. A
            // null-mix array must NOT be a record: its element is now a CELL but
            // the per-field types stay raw (null/string), and the whole-array
            // reader (var_dump) then decodes the fields raw → garbage/crash.
            if ($allStrConstKeys && !$hetSubArrays && !$hasNullMix && \count($recordFields) > 0) {
                $node->type = Type::record($recordFields, $vt);
                return $node->type;
            }
            // MIXED-KEY literal (`['color' => …, 5 => …]`, or a keyless entry
            // beside a string key): the key kinds disagree, and `unionWith`
            // collapses `string ∪ int` to UNKNOWN — which reads as neither an
            // assoc nor a cell-keyed array, so foreach fell back to a raw i64
            // key and printed a string key as its pointer. Such an array's key
            // is int-OR-string at runtime, so it must ride a tagged CELL, the
            // shape inferForeach already expects ("incl. a MIXED literal-key
            // array"). A single-kind literal is untouched.
            $kt = $keyType ?? Type::unknown();
            if (\count($keyKinds) >= 2 || $kt->kind === Type::KIND_UNKNOWN) {
                $kt = Type::cell();
            }
            $node->type = Type::assoc($kt, $vt);
            return $node->type;
        }
        // Heterogeneous vec literal (≥2 distinct concrete element kinds, e.g.
        // `[1, "x"]`) → element is a NaN-boxed cell so each entry keeps its own
        // runtime tag; foreach/is_*/truthiness then dispatch by tag instead of
        // reading the raw i64. Homogeneous-unknown stays unknown (no boxing).
        $vt = $valType ?? Type::unknown();
        // An erased spread beside a concrete element (`$r = [...$r, [$p, 2]]`
        // with `$r = []` before the loop) is no less heterogeneous: the spread's
        // words are whatever its buffer hint says, the concrete one is raw, and
        // one unstamped buffer can hold neither. Cells, boxed by the source hint
        // ({@see EmitLlvm::emitArraySpreadUnified}).
        if ($vt->kind === Type::KIND_UNKNOWN
            && (count($concreteKinds) >= 2 || ($erasedSpread && count($concreteKinds) >= 1))) {
            $vt = Type::cell();
        } elseif ($vt->kind === Type::KIND_NULL) {
            $vt = Type::cell();
        } elseif ($hasNullMix) {
            $vt = Type::cell();
        } elseif ($hetSubArrays && $vt->isArray()) {
            $vt = Type::cell();
        }
        $node->type = Type::vec($vt);
        return $node->type;
    }

    /** The literal key of an index node — an int or string constant — or null. */
    private function constKeyOf(Node $index): int|string|null
    {
        if ($index->kind === Node::KIND_INT_CONST) { return $index->value; }
        if ($index->kind === Node::KIND_STRING_CONST) { return $index->value; }
        return null;
    }

    /** php's array-key cast of a statically float or null key: a float truncates to int, null is "". */
    private function normalizedArrayKey(Node $key, bool $arrayBase): Node
    {
        if (!$arrayBase) { return $key; }
        $k = $key->type->kind;
        if ($k === Type::KIND_FLOAT) { return new Cast('int', $key, Type::int_()); }
        if ($k === Type::KIND_NULL && $key instanceof NullConst && $key->asKey) {
            return new StringConst('', Type::string_());
        }
        return $key;
    }

    private function inferArrayAccess(ArrayAccess_ $node): Type
    {
        $at = $this->inferNode($node->array);
        $this->inferNode($node->index);
        $node->index = $this->normalizedArrayKey($node->index, $at->isArray());
        // An ERASED element read is honestly a CELL: the emitter decodes the
        // word by the buffer's element hint at every read whose result is a
        // cell (docs/design/value-channels.md), so an element nobody typed
        // arrives self-describing and its consumers unbox by type. Typed
        // `unknown` it was the raw word — right only while the buffer happened
        // to hold raw scalars, and a raw pointer under a cell claim everywhere
        // else (the asort/arsort rebuild handed `$len - 1` a raw 11 as a cell).
        $node->shapeCheck = 0;
        if ($at->isArray()) {
            $e = $at->element;
            $node->type = ($e === null || $e->kind === Type::KIND_UNKNOWN) ? Type::cell() : $e;
            // A constant key on a SHAPE reads the FIELD type — the early unbox
            // the shape exists for. The emitter strips the tag by this type and
            // checks it first ({@see ArrayAccess_::$shapeCheck}); a cell field
            // stays a cell and needs neither. A key the shape does not name
            // keeps the element type here and is a TypeCheck error.
            $k = $this->constKeyOf($node->index);
            if ($k !== null && $at->isShape()) {
                $ft = $at->shapeField($k);
                if ($ft !== null) {
                    $node->type = $ft->kind === Type::KIND_UNKNOWN ? Type::cell() : $ft;
                    if ($ft->kind !== Type::KIND_CELL && $ft->kind !== Type::KIND_UNKNOWN) {
                        $node->shapeCheck = $at->shapeFieldNullable($k) ? 2 : 1;
                    }
                }
            }
        }
        // (a `callable` may be an array callable: `method_exists(...$controller)` reads `$controller[0]`)
        if ($at->kind === Type::KIND_CELL || $at->kind === Type::KIND_UNKNOWN || $at->kind === Type::KIND_CLOSURE) {
            $node->type = Type::cell();
        }
        // `$s[$i]` on a string yields a 1-char string.
        if ($at->kind === Type::KIND_STRING) {
            $node->type = Type::string_();
        }
        // `$obj[$k]` on an ArrayAccess object → offsetGet()'s return type.
        if ($at->kind === Type::KIND_OBJ && ($at->class ?? '') !== ''
            && $this->classImplementsT($at->class, 'ArrayAccess')) {
            $node->type = $this->iterMethodReturn($at->class, 'offsetGet', Type::unknown());
            // `$o[$k]` IS `$o->offsetGet($k)`, so a receiver that bound the
            // class's type parameters (`UInt16Array<Kind>` in a property or a
            // parameter) names the result the same way a method call does —
            // when that leaves the representation alone (the same scalar,
            // named). A binding that would change it stays on the call path.
            $bound = $this->genericReturnType($at->class, 'offsetGet', $at);
            if ($bound !== null && $bound->kind === $node->type->kind) { $node->type = $bound; }
            // A SplFixedArray bound to a class (`@extends SplFixedArray<Token>`):
            // the buffer holds the object's tagged cell word, and the emitter
            // strips it to the pointer, so the read is the class — a direct
            // property load and call instead of a name lookup on a cell.
            elseif ($bound !== null && $bound->kind === Type::KIND_OBJ && ($bound->class ?? '') !== ''
                && !isset($this->enums[$bound->class])
                && ($node->type->kind === Type::KIND_CELL || $node->type->kind === Type::KIND_UNKNOWN)
                && $this->fixedArrayGetPlain($at->class)) {
                $node->type = $bound;
            }
        } elseif ($at->kind === Type::KIND_OBJ && ($at->class ?? '') !== '' && $node->type->kind === Type::KIND_UNKNOWN) {
            // an interface / base that is not ArrayAccess itself, held by an implementor that is (`Application $app`):
            // whatever that class's offsetGet answers
            foreach ($this->classes as $sub) {
                if ($this->classImplementsT($sub->name, $at->class) && $this->classImplementsT($sub->name, 'ArrayAccess')) {
                    $node->type = Type::cell();
                    break;
                }
            }
        }
        return $node->type;
    }

    /** Whether no class at or below `$cls` replaces SplFixedArray's own `getIterator`. */
    private function fixedArrayIterPlain(string $cls): bool
    {
        if (!isset($this->fixedArrayIterPlainMemo[$cls])) {
            $plain = true;
            foreach ($this->classes as $sub) {
                if ($this->classImplementsT($sub->name, $cls)
                    && $this->resolveMethodClass($sub->name, 'getIterator') !== 'SplFixedArray') { $plain = false; break; }
            }
            $this->fixedArrayIterPlainMemo[$cls] = $plain;
        }
        return $this->fixedArrayIterPlainMemo[$cls];
    }

    private function containsYield(Node $n): bool
    {
        if ($n->kind === Node::KIND_YIELD) { return true; }
        foreach (Walk::children($n) as $c) {
            if ($this->containsYield($c)) { return true; }
        }
        return false;
    }

    /**
     * Whether `$cls` and every class below it read `$o[$i]` through the
     * prelude's own SplFixedArray::offsetGet — the only reader the emitter
     * unboxes to the bound class ({@see EmitLlvmArrays::fixedArrayIsPlain}).
     */
    private function fixedArrayGetPlain(string $cls): bool
    {
        if ($cls === '' || !isset($this->classes[$cls]) || !$this->classImplementsT($cls, 'SplFixedArray')) { return false; }
        if (!isset($this->fixedArrayGetPlainMemo[$cls])) {
            $plain = true;
            foreach ($this->classes as $sub) {
                if ($this->classImplementsT($sub->name, $cls)
                    && $this->resolveMethodClass($sub->name, 'offsetGet') !== 'SplFixedArray') { $plain = false; break; }
            }
            $this->fixedArrayGetPlainMemo[$cls] = $plain;
        }
        return $this->fixedArrayGetPlainMemo[$cls];
    }

    private function inferStoreElement(StoreElement $node): Type
    {
        $undefBase = $node->array->kind === Node::KIND_LOAD_LOCAL && !isset($this->localTypes[$node->array->name]);
        $at = $this->inferNode($node->array);
        $it = $this->inferNode($node->index);
        $node->index = $this->normalizedArrayKey($node->index, $at->isArray());
        $vt = $this->inferNode($node->value);
        // A constant-key store into a SHAPED local writes one declared field:
        // the local keeps its shape (the re-narrowing arms below would drop the
        // fields). A key the shape does not name, or a dynamic key, falls
        // through — the shape no longer describes the buffer. The value/field
        // kind agreement is TypeCheck's.
        if ($node->array->kind === Node::KIND_LOAD_LOCAL && $at->isShape()) {
            $k = $this->constKeyOf($node->index);
            if ($k !== null && $at->shapeField($k) !== null) {
                $node->type = $vt;
                return $vt;
            }
        }
        // `$s = null; … $s[k] = v`: the write makes an array of the null local — it holds a cell from here on
        if ($node->array->kind === Node::KIND_LOAD_LOCAL && $at->kind === Type::KIND_NULL) {
            $node->array->type = Type::cell();
            $this->localTypes[$node->array->name] = Type::cell();
            $at = $node->array->type;
        }
        // `$out[] = v` on a vec local refines its element type, so a
        // freshly-`[]`-built vec picks up its element shape (e.g. cell
        // when appending boxed JSON values).
        if ($node->array->kind === Node::KIND_LOAD_LOCAL) {
            $name = $node->array->name;
            if ($at->isAssoc()
                || isset($this->assocLocals[$name]) && $at->isVec()
                // `$list['k'] = v` on a local undefined on this path (assigned in the else arm): the write makes the array
                || ($undefBase && $at->kind === Type::KIND_UNKNOWN && $it->kind === Type::KIND_STRING && !isset($this->currentParamTypes[$name]))) {
                // assoc local: refine the value element across string-keyed stores.
                // The running element comes off the TYPE, not off `isAssoc()`: a
                // CELL-KEYED assoc reports isVec() (isAssoc is string-key-only,
                // see the key note below), so keying on it threw the element away
                // on every store and the LAST store's value type became the whole
                // element. `$out[$k] = $mixed` then `$out['x'] = [1,2]` demoted a
                // cell element to `vec[int]` — and the function's return type with
                // it, so a caller rebuilt the boxed array as if its values were
                // raw (SIGSEGV) or read them raw (garbage floats).
                $cur = $at->element ?? null;
                $elem = isset($this->nestedCellVecLocals[$name])
                    ? Type::vec(Type::cell())
                    : (isset($this->cellElemLocals[$name])
                        ? Type::cell() : $this->arrayElemMerge($cur, $vt));
                // A MIXED-key local (cellKeyLocals) rides a tagged cell key — a
                // string-keyed store must NOT re-narrow it to assoc[string], which
                // would drop the int keys (foreach then reads an int key as a
                // string ptr → SIGSEGV). `isAssoc()` is string-key-only, so a
                // cell-keyed assoc reports isVec() and its key would otherwise
                // collapse to string here.
                $key = isset($this->cellKeyLocals[$name]) ? Type::cell()
                    : ($at->isAssoc() ? ($at->key ?? Type::string_()) : Type::string_());
                $this->localTypes[$name] = Type::assoc($key, $elem);
                if ($undefBase && $at->kind === Type::KIND_UNKNOWN) {
                    $node->array->type = $this->localTypes[$name];
                }
            } elseif ($at->isVec()
                || ($at->kind === Type::KIND_UNKNOWN && $it->kind !== Type::KIND_STRING
                    // An ERASED PARAM holds the caller's elements, which this
                    // store says nothing about: `$a[] = 9` on a closure's bare
                    // `array $a` fed `mk(): mixed` retyped it vec[int] and the
                    // boxed `1, 2` rendered as raw words.
                    && !isset($this->currentParamTypes[$name]))) {
                // A STRING-keyed store into an ERASED local says nothing about the
                // container, and this arm would claim two things at once: that it is
                // a VEC (it is not — the key is a string) and that its element type
                // is the one value just stored. `arrayElemMerge(null, $vt)` returns
                // $vt verbatim, so ONE store retypes the WHOLE local, which is only
                // sound for a homogeneous container. symfony's TextDescriptor walks
                // an erased `getNamespaces(): array` and writes
                // `$namespace['commands'] = array_filter(...)` — that retyped
                // $namespace to vec[array], so the SIBLING `$namespace['id']`, a
                // string, became statically an ARRAY and rendered as its raw carrier
                // word. Leaving the local UNKNOWN routes every subscript through the
                // runtime render/classify path, which is what already works for the
                // elements the same function reads without storing.
                // A vec local (`$out[] = v` on a real vec) still refines: there the
                // container shape is known, only the element is being learned.
                $cur = $at->element ?? null;
                $elem = isset($this->nestedCellVecLocals[$name])
                    ? Type::vec(Type::cell())
                    : (isset($this->cellElemLocals[$name])
                        ? Type::cell() : $this->arrayElemMerge($cur, $vt));
                $unset = !isset($this->localTypes[$name]);
                $this->localTypes[$name] = Type::vec($elem);
                if ($unset) {
                    // `$p[] = v` on a never-stored local creates its array: the write sees the array it makes
                    $node->array->type = $this->localTypes[$name];
                }
            }
        }
        $node->type = $vt;
        return $vt;
    }

    private function inferNewObj(NewObj $node): Type
    {
        foreach ($node->args as $a) {
            $this->inferNode($a);
        }
        $this->adoptLitParamElem($node->args, $node->class . '____construct', 1);
        return $node->type;
    }

    private function inferDynProp(DynProp_ $node): Type
    {
        $this->inferNode($node->object);
        $this->inferNode($node->name);
        $node->type = Type::cell();
        return $node->type;
    }

    private function inferStoreDynProp(StoreDynProp_ $node): Type
    {
        $this->inferNode($node->object);
        $this->inferNode($node->name);
        $vt = $this->inferNode($node->value);
        $node->type = $vt;
        return $vt;
    }

    private function inferPropertyAccess(PropertyAccess_ $node): Type
    {
        $objType = $this->inferNode($node->object);
        if ($objType->kind === Type::KIND_OBJ && $objType->class === 'Ffi\\Ptr' && $node->property === 'address'
            && !isset($this->classes['Ffi\\Ptr'])) {
            $node->type = Type::int_();
            return $node->type;
        }
        // `$byte->value` on a `#[TypeDef]` receiver IS `$c` — the value and its one
        // property are the same scalar. Type it as the BARE carrier: reading the
        // property is where the TypeDef ends and a plain int/float begins, which
        // is exactly what lets `$this->v + 1` do arithmetic without CheckTypeDefs
        // objecting. (EmitLlvm emits the receiver itself; there is no load.)
        $td = $objType->typeDefClass();
        if ($td !== null && isset($this->typeDefs[$td])
            && $node->property === $this->typeDefs[$td]->typeDefProp) {
            $node->type = $objType->stripTypeDef();
            return $node->type;
        }
        // A property PATH narrowed by an enclosing `$local->prop instanceof C`
        // wins (the branch-local map; see narrowFromCond) — so a `mixed` prop
        // holding an object resolves `$local->prop->field` to a typed offset.
        $pk = $this->propPathKey($node);
        if ($pk !== null && isset($this->localTypes[$pk])) {
            $node->type = $this->localTypes[$pk];
            return $node->type;
        }
        // A nullable-enum CELL (`Enum::tryFrom(...)->name`) carries the enum
        // class — resolve `->name`/`->value` to its real type (emitEnumProp
        // unboxes the singleton), BEFORE the generic tagged-cell fallthrough.
        if ($objType->kind === Type::KIND_CELL && $objType->class !== null
            && isset($this->enums[$objType->class])) {
            $ed = $this->enums[$objType->class];
            $node->type = ($node->property === 'value' && $this->edBacking($ed) === 'int')
                ? Type::int_() : Type::string_();
            return $node->type;
        }
        // `$cell->prop` (tagged object, e.g. json_decode result) → cell.
        if ($objType->kind === Type::KIND_CELL) {
            $node->type = Type::cell();
            return $node->type;
        }
        if ($objType->kind === Type::KIND_UNION) {
            $pt = $this->unionPropType($objType, $node->property);
            if ($pt !== null) { $node->type = $pt; }
            return $node->type;
        }
        // Erased receiver (`$x->p` where `$x` lost its class): recover the value
        // as a tagged CELL — emitPropertyAccess routes such a read to
        // emitRawPropByClassId, which reads `$p` at its REAL per-holder offset
        // and boxes it by the slot's declared type. Typing the RESULT cell keeps
        // the codegen (boxed) and the consumer (echo/var_dump/=== dispatch on the
        // tag) in agreement, instead of the raw-i64 misread of a string/float slot.
        if ($objType->kind === Type::KIND_UNKNOWN) {
            $node->type = Type::cell();
            return $node->type;
        }
        // Enum ->name (string) / ->value (backing type).
        if ($objType->kind === Type::KIND_OBJ
            && $objType->class !== null
            && isset($this->enums[$objType->class])) {
            $ed = $this->enums[$objType->class];
            if ($node->property === 'value' && $this->edBacking($ed) === 'int') {
                $node->type = Type::int_();
            } else {
                $node->type = Type::string_();
            }
            return $node->type;
        }
        if ($objType->kind === Type::KIND_OBJ
            && $objType->class !== null
            && isset($this->classes[$objType->class])) {
            $cd = $this->classes[$objType->class];
            if (isset($cd->propertyTypes[$node->property])) {
                $pt = $cd->propertyTypes[$node->property];
                // A bare `array` hint erases its ELEMENT, so propertyTypes holds
                // KIND_UNKNOWN — but the slot really carries an array pointer,
                // which is how emitClone and the store path already treat it.
                // Reading it as plain unknown made every cell consumer box_int
                // the pointer: `var_dump($o->items)` printed int(4303224840).
                if ($pt->kind === Type::KIND_UNKNOWN
                    && ($cd->propertyArrayHinted[$node->property] ?? false)) {
                    $pt = Type::vec(Type::unknown());
                }
                // A read this scope may not make falls back to __get: its value is
                // __get's, not the declared slot's.
                $mt = $this->classDefinesMagic($objType->class, '__get') && $this->propReadDenied($objType->class, $node->property)
                    ? ($this->magicReturnType($objType->class, '__get') ?? Type::cell()) : null;
                $node->type = $mt ?? $pt;
            } elseif ($cd->usesBag()) {
                // Undeclared property on a bag class → tagged cell.
                $node->type = Type::cell();
            } elseif ($this->classDefinesMagic($objType->class, '__get')) {
                // Undeclared property on a class with __get → __get's resolved
                // return type (a concrete string/int rides raw; a mixed return
                // rides a tagged cell). Matching the type is what lets `echo
                // $obj->magic` render correctly instead of a raw ptr-as-int.
                $rt = $this->magicReturnType($objType->class, '__get');
                $node->type = $rt ?? Type::cell();
            } else {
                // Subclass-only property read through a base-typed
                // object (`$stmt->decl` where `$stmt: Stmt` but the
                // runtime object is a `ClassStmt`). Borrow the type
                // from a subclass that declares it; EmitLlvm resolves
                // the matching layout offset the same way.
                // No subclass declares it: EmitLlvm reads it by class_id
                // (emitRawPropByClassId), which answers a tagged cell — a
                // bag value, another holder's boxed slot, or null.
                $node->type = $this->subclassPropType($objType->class, $node->property)
                    ?? Type::cell();
            }
        } elseif ($objType->kind === Type::KIND_OBJ && $objType->class !== null
            && $node->type->kind === Type::KIND_UNKNOWN) {
            // An interface receiver (`Throwable $e`): no layout of its own, the
            // same class_id read as an undeclared property on a class.
            $node->type = $this->subclassPropType($objType->class, $node->property)
                ?? Type::cell();
        }
        return $node->type;
    }

    private string $inferFnName = '';

    /** Mirror of EmitLlvm::propAccessError for the function being inferred: whether it may NOT read $cls::$prop. */
    private function propReadDenied(string $cls, string $prop): bool
    {
        $pm = ($this->classes[$cls] ?? null)?->propertyMeta[$prop] ?? null;
        if ($pm === null || $pm->isStatic || $pm->visibility === 'public' || $pm->declaringClass === '') { return false; }
        $canon = fn(string $c): string => isset($this->classes[$c]) && $this->classes[$c]->originClass !== '' ? $this->classes[$c]->originClass : $c;
        if ($pm->visibility === 'private' && $canon($pm->declaringClass) !== $canon($cls)) { return false; }
        $nm = $this->inferFnName;
        if ($nm === '__main') { $scope = ''; }
        elseif (\strncmp($nm, '__', 2) === 0) { return false; }
        else {
            $scope = '';
            $i = \strpos($nm, '__', 1);
            while ($i !== false) {
                $c = \substr($nm, 0, $i);
                if (isset($this->classes[$c])) { $scope = $c; }
                $i = \strpos($nm, '__', $i + 1);
            }
        }
        if ($pm->visibility === 'private') { return $canon($scope) !== $canon($pm->declaringClass); }
        if ($scope === '') { return true; }
        return !($scope === $pm->declaringClass || $this->classExtends($scope, $pm->declaringClass)
            || $this->classExtends($pm->declaringClass, $scope));
    }

    private function inferStoreProperty(StoreProperty $node): Type
    {
        $ot = $this->inferNode($node->object);
        $vt = $this->inferNode($node->value);
        // An empty `[]` (or vec) default stored into an assoc property must
        // emit an assoc buffer — otherwise the ctor lays out a vec and the
        // first string-keyed store faults. Retype the literal to match.
        if ($node->value->kind === Node::KIND_ARRAY_LIT
            && ($vt->isVec() || $vt->kind === Type::KIND_UNKNOWN)
            && $ot->kind === Type::KIND_OBJ && $ot->class !== null
            && isset($this->classes[$ot->class])) {
            $pt = $this->classes[$ot->class]->propertyTypes[$node->property] ?? null;
            $ptCell = $pt !== null && $pt->element !== null
                && $pt->element->kind === Type::KIND_CELL;
            if ($pt !== null && ($pt->isAssoc() || $ptCell)) {
                $node->value->type = $pt;
                $vt = $pt;
            }
        }
        $node->type = self::assignedType($vt, $ot->kind === Type::KIND_OBJ && $ot->class !== null && isset($this->classes[$ot->class])
            ? ($this->classes[$ot->class]->propertyTypes[$node->property] ?? null) : null);
        return $node->type;
    }

    /** The type of assigning a `$value` to a slot of type `$slot`: a cell the slot coerces to a number is that number (`return $o->n = $mixed`). */
    private static function assignedType(Type $value, ?Type $slot): Type
    {
        return $slot !== null && $value->kind === Type::KIND_CELL && ($slot->kind === Type::KIND_INT || $slot->kind === Type::KIND_FLOAT || $slot->kind === Type::KIND_BOOL) ? $slot : $value;
    }

    /** @var array<string, bool> {@see collectRefElemBases} */
    private array $refElemBases = [];
    /** {@see \Compile\Mir\Module::$hasRefStoredElems} */
    private bool $hasRefStoredElems = false;

    /**
     * A by-value array PARAM whose element channel this frame made a cell (a
     * reference to one of its elements, a by-ref sink of another kind) still
     * ARRIVES in its declared representation: `vec[int]` from every caller.
     * Its slot turns cell at one entry store — the value keeps the param's
     * type and the store rebuilds it with boxed elements (forward-cellify) —
     * instead of every read claiming cells over a buffer of raw ints.
     */
    private function cellElemParamEntry(FunctionDef $fn): void
    {
        $i = -1;
        foreach ($fn->params as $p) {
            $i = $i + 1;
            if (!isset($this->cellElemLocals[$p->name]) || $p->byRef || $p->variadic) { continue; }
            $pt = $this->paramArrivalType($fn, $i);
            if (!$pt->isArray() || $pt->isShape() || $pt->element === null) { continue; }
            $ek = $pt->element->kind;
            if ($ek === Type::KIND_CELL || $ek === Type::KIND_UNKNOWN) { continue; }
            $this->localTypes[$p->name] = $pt;
            $planted = false;
            foreach ($fn->body->stmts as $st) {
                if ($st->kind !== Node::KIND_STORE_LOCAL || $st->name !== $p->name) { continue; }
                $v = $st->value;
                if ($v instanceof \Compile\Mir\LoadLocal && $v->arriving) { $planted = true; }
            }
            if ($planted) { continue; }
            $cellT = $pt->isAssoc() && $pt->key !== null ? Type::assoc($pt->key, Type::cell()) : Type::vec(Type::cell());
            $arg = new \Compile\Mir\LoadLocal($p->name, $pt);
            $arg->arriving = true;
            $entry = new \Compile\Mir\StoreLocal($p->name, $arg, $cellT);
            $fn->body->stmts = \array_merge([$entry], $fn->body->stmts);
        }
    }

    private function byValueParamElemClass(FunctionDef $fn, string $name): string
    {
        $i = -1;
        foreach ($fn->params as $p) {
            $i = $i + 1;
            if ($p->name !== $name) { continue; }
            $pt = $this->paramArrivalType($fn, $i);
            if ($p->byRef || $p->variadic || !$this->isTypedElemArray($pt)) { return ''; }
            return $this->typeValueClass($pt->element);
        }
        return '';
    }

    private function collectRefElemBases(Node $n): void
    {
        // A STORABLE reference to an element (`[&$a[$k]]`, an `&...$xs` pack
        // argument) promotes it exactly as `$r = &$a[$k]` does: the slot then
        // holds a reference box, so the whole buffer is a cell channel. Left
        // typed, `string[]` refused the program at emit.
        $src = null;
        if ($n instanceof \Compile\Mir\RefAddr_) { $src = $n->lvalue; }
        elseif ($n instanceof \Compile\Mir\RefCell_) { $src = $n->refSource; }
        // An element handed to a param that keeps the reference is promoted the same way.
        elseif ($n instanceof \Compile\Mir\ArrayAccess_ && $n->refStored) { $src = $n; }
        if ($src !== null && $src->kind === Node::KIND_ARRAY_ACCESS) {
            $b = $src;
            $guard = 0;
            while ($b instanceof \Compile\Mir\ArrayAccess_ && $guard < 16) {
                $b = $b->array;
                $guard = $guard + 1;
            }
            if ($b instanceof \Compile\Mir\LoadLocal) { $this->refElemBases[$b->name] = true; }
        }
        foreach (Walk::children($n) as $c) { $this->collectRefElemBases($c); }
    }
    private function collectElemRefTargetsInfer(Node $n): void
    {
        if ($n instanceof \Compile\Mir\RefAddr_ && $n->lvalue instanceof \Compile\Mir\ArrayAccess_) {
            $lv = $n->lvalue;
            $el = $lv->array->type->element ?? null;
            $ek = $el === null ? Type::KIND_UNKNOWN : $el->kind;
            $root = $lv->array;
            $guard = 0;
            while ($root instanceof \Compile\Mir\ArrayAccess_ && $guard < 16) { $root = $root->array; $guard = $guard + 1; }
            if ($ek === Type::KIND_CELL || $ek === Type::KIND_UNKNOWN || $root instanceof \Compile\Mir\LoadLocal) {
                $this->refCellLocalsCur[$n->target] = true;
            }
        }
        foreach (Walk::children($n) as $c) { $this->collectElemRefTargetsInfer($c); }
    }
}
