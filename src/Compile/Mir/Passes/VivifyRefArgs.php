<?php

namespace Compile\Mir\Passes;

use Compile\Mir\DefinedLocals;
use Compile\Mir\FunctionDef;
use Compile\Mir\Module;
use Compile\Mir\Node;
use Compile\Mir\NullConst;
use Compile\Mir\Pass;
use Compile\Mir\StoreLocal;
use Compile\Mir\Type;
use Compile\Mir\Walk;

/**
 * Define the locals whose ONLY definition is a by-reference argument position.
 *
 * Passing an UNDEFINED variable by reference is how php spells an
 * out-parameter: the call creates it as NULL and the callee writes through it.
 * Only *reading* an undefined variable warns. We used to refuse the program
 * outright —
 *
 *   MIR.verify: dangling local $collected read in __main but never defined
 *
 * — and the refusal was, perversely, the only thing keeping the program alive:
 * without a `StoreLocal` the local never gets a slot ({@see
 * EmitLlvmLocals::preallocateLocals} allocates on stores), so
 * `isByRefAddressable` says no, the by-ref arm at the call site is skipped, and
 * {@see EmitLlvmLocals::emitLoadLocal} hands the callee a literal `i64 0` to
 * store through.
 *
 * One synthesized entry init fixes the whole chain at once: `Verify` sees a
 * definition, `preallocateLocals` mints the alloca, the slot is genuinely
 * initialized, and the emitter's existing address path fires. Nothing else in
 * the pipeline changes.
 *
 * Placing the store at function ENTRY is sound precisely because the local has
 * no definition ANYWHERE in the function — there is nothing to clobber, and a
 * call inside a loop must not re-null the variable on every iteration.
 *
 * The value is NULL, not the parameter type's zero. {@see
 * LowerFromAst::collectRefOutInits} does use `[]` for an array out-param, and
 * is right to: `#[RefOut]` is an explicit promise that the callee always
 * writes, so the init is never observable. A bare `&$x` carries no such
 * promise — `function maybe(bool $do, ?array &$out) { if ($do) { $out = [1]; } }`
 * called with `false` leaves php's NULL, and `[]` would print `array(0) {}`.
 * The declared type still rides along on `declaredType` so the slot keeps the
 * callee's element repr instead of re-inferring to `unknown`.
 *
 * ⚠ A `MethodCall_` whose receiver class is not statically known is SKIPPED.
 * The emitter widens harder than this pass does ({@see
 * EmitLlvmObjects::emitMethodCall} falls back to scanning every class for a
 * declarer), so for an erased receiver the two disagree — but only in the safe
 * direction: the emitter finds a mask, this pass did not vivify, no slot
 * exists, and `Verify` still throws. A miss here is loud, never silent.
 */
final class VivifyRefArgs implements Pass
{
    public const NAME = 'vivify-ref-args';

    public function name(): string { return self::NAME; }

    /**
     * The first of `$fnNames` that declares method `$method` (`Class__method`, keyed off the FIRST `__`).
     * One rule for every pass that must resolve an erased receiver the same way.
     *
     * @param string[] $fnNames
     */
    public static function firstDeclarer(array $fnNames, string $method): string
    {
        foreach ($fnNames as $fname) {
            $i = \strpos($fname, '__');
            if ($i !== false && \substr($fname, $i + 2) === $method) { return $fname; }
        }
        return '';
    }

    /**
     * An argument php sends by value (`ZEND_SEND_VAL`): a by-reference parameter refuses it with an Error. A call result
     * is not one (php raises a Notice and passes a copy).
     */
    public static function isSendValue(Node $a): bool
    {
        $k = $a->kind;
        // a temporary spilled in place (`($__fb_N = f())`) is what it holds
        if ($a instanceof StoreLocal && \str_starts_with($a->name, '__fb_')) { return self::isSendValue($a->value); }
        return $k === Node::KIND_INT_CONST || $k === Node::KIND_FLOAT_CONST || $k === Node::KIND_STRING_CONST
            || $k === Node::KIND_BOOL_CONST || $k === Node::KIND_NULL_CONST || $k === Node::KIND_ARRAY_LIT
            || $k === Node::KIND_ADD || $k === Node::KIND_SUB || $k === Node::KIND_MUL || $k === Node::KIND_DIV
            || $k === Node::KIND_MOD || $k === Node::KIND_NEG || $k === Node::KIND_NOT || $k === Node::KIND_BITOP
            || $k === Node::KIND_BITNOT || $k === Node::KIND_CONCAT || $k === Node::KIND_CMP || $k === Node::KIND_CAST
            || $k === Node::KIND_NEW_OBJ || $k === Node::KIND_NEW_DYN_OBJ || $k === Node::KIND_CLOSURE
            || $k === Node::KIND_STORE_LOCAL || $k === Node::KIND_STORE_ELEMENT || $k === Node::KIND_STORE_PROPERTY
            || $k === Node::KIND_STORE_STATIC_PROP || $k === Node::KIND_INCDEC || ($a instanceof \Compile\Mir\Ternary && $a->source)
            || $k === Node::KIND_NULLCOALESCE || $k === Node::KIND_CLONE;
    }

    /** @return string[] */
    public function requires(): array { return [InferTypes::NAME]; }

    /** @var array<string, bool[]> mangled fn name → per-param by-ref mask */
    private array $refMasks = [];

    /** @var array<string, array<int, bool>> fn → user by-ref params that refuse php's null (non-nullable scalar) */
    private array $nullRefused = [];

    /** @var array<string, Type[]> mangled fn name → per-param declared type */
    private array $paramTypes = [];

    /** @var array<string, int> closure fn name → capture count */
    private array $closureCaptures = [];

    /** Bit `i` ⟺ some closure declares its call slot `i` by-ref
     *  ({@see \Compile\Mir\FunctionSignatures::closureRefUnion}). */
    private int $closureRefUnion = 0;

    /** Bit `i` ⟺ some user function a string can name (not a closure, not an instance method) declares its
     *  parameter `i` by-ref: a string callee's (or an erased one's) possible by-ref slots. */
    private int $fnRefUnion = 0;

    /** Bit `i` ⟺ some user instance method declares its argument `i` by-ref: an array callable's (`[$o, 'm']`) slots. */
    private int $methRefUnion = 0;

    /** The program turns a run-time callable value into a Closure (`__mc_closure_from`): a Closure may wrap any function. */
    private bool $closureFromAny = false;

    /** @var array<string, array<string, bool>> property → classes declaring it `Closure` / `?Closure` */
    private array $closureProps = [];

    /**
     * A callee that can only hold a Closure: a property every receiver class declares `Closure` (a `callable` value, typed
     * closure too, may be an array or a string naming any function).
     */
    private function closureTyped(Node $callee): bool
    {
        if ($callee->kind !== Node::KIND_PROPERTY_ACCESS) { return false; }
        $pa = $this->asPropAccess($callee);
        $cls = $pa->object->type->kind === Type::KIND_OBJ ? \ltrim((string)$pa->object->type->class, '\\') : '';
        return $cls !== '' && isset($this->closureProps[$pa->property][$cls]);
    }

    /** @var array<string, string> method name → some declaring fn (interface receivers) */
    private array $anyDeclarer = [];

    /** @var array<string, string[]> method name → every declaring fn (an interface receiver: any implementation may keep the reference) */
    private array $allDeclarers = [];

    /** @var array<string, string> class name → parent class name */
    private array $classParent = [];

    /** @var array<string, true> locals already defined in the current function */
    private array $defined = [];

    /** @var array<string, Type> candidate local → the callee's declared param type */
    private array $candidates = [];

    /** @var array<string, bool> every local the current function reads */
    private array $reads = [];

    /** @var array<string, true> locals written so far, in source order, in the current function */
    private array $written = [];

    /** @var array<string, true> locals handed to a by-reference parameter before any write of them */
    private array $early = [];

    /** @var array<string, true> locals php auto-vivifies as an ARRAY (`$x[] = v`) */
    private array $autoviv = [];

    /** @var array<string, bool[]> fn → per-param: the callee STORES a reference to this by-ref param */
    private array $refStoring = [];

    /** @var array<string, bool[]> method name → per-ARGUMENT: SOME holder of the name stores a reference there */
    private array $storingByMethod = [];

    /** @var bool[] per-ARGUMENT: SOME function of the module stores a reference there */
    private array $storingAny = [];

    /** @var array<int, int[]> argument position → the required argument counts of the functions behind {@see $storingAny} */
    private array $storingArity = [];

    /** @var array<string, int> fn → the arguments a call must pass it (past {@see $argBase}) */
    private array $arity = [];

    /** @var array<string, bool> {@see Module::$refStoredPropNames} */
    private array $storedProps = [];

    /** @var array<string, bool> {@see Module::$refStoredProps} */
    private array $storedPropKeys = [];

    /** @var array<string, array<int, bool>> native: fn → its by-ref params that are cells: an element handed to one is a cell, as one the callee keeps */
    private array $cellRefs = [];

    /** Some element argument was marked {@see \Compile\Mir\ArrayAccess_::$refStored}. */
    private bool $storedElems = false;

    /** @var array<string, int> fn → parameter index of its argument 0 (receiver / captures first) */
    private array $argBase = [];

    /** @var array<string, true> locals handed to such a param in the current function */
    private array $holds = [];

    /** @var array<string, true> {@see holdRefSlots}' locals of the current function */
    private array $slotHolds = [];

    /** The function being walked is prelude / stdlib code. */
    private bool $internalFn = false;

    /** @var array<string, string> placeholder `$o->m(...)` closure → method name ({@see FunctionDef::$fccMethod}) */
    private array $fccShim = [];

    public function run(Module $module): Module
    {
        $this->refMasks = [];
        $this->paramTypes = [];
        $this->nullRefused = [];
        $this->cellRefs = [];
        $this->anyByRef = false;
        /** @var array<string, bool[]> $methodMasks */
        $methodMasks = [];
        foreach ($module->functions as $fn) {
            $mask = [];
            $ptypes = [];
            foreach ($fn->params as $p) {
                $k = $p->type->kind;
                if ($p->byRef && !$fn->isPrelude && !$fn->isExtern && !$p->refOut && !$p->nullHinted && !($p->default instanceof NullConst)
                    && ($k === Type::KIND_INT || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL || $k === Type::KIND_STRING)) {
                    $this->nullRefused[$fn->name][\count($mask)] = true;
                }
                if ($p->byRef && $k === Type::KIND_CELL && \Manticore\CompileArgs::$backend === 'native') {
                    $this->cellRefs[$fn->name][\count($mask)] = true;
                }
                $mask[] = $p->byRef;
                // A declared `array` / `?array` lowers to KIND_UNKNOWN, which
                // rides RAW — a fresh slot typed that way cannot describe what
                // the callee wrote and reads back as denormal doubles. Give the
                // VIVIFIED slot a CELL: the one repr that carries both php's
                // NULL (the callee may skip the write) and whatever array shape
                // the callee builds, without committing to a key or element
                // repr up front. The call site then adapts through the existing
                // cell-lvalue/raw-param scratch-and-rebox path.
                //
                // ⛔ Retyping the PARAMETER itself to cell was tried and is
                // wrong: a closure's `use (&$x)` capture is also a by-ref
                // param, but it binds an ADDRESS rather than carrying a value,
                // and blanket-retyping broke the self-host build outright.
                // Only the caller's own slot is ours to choose.
                $ptypes[] = ($p->type->kind === Type::KIND_UNKNOWN)
                    ? Type::cell()
                    : $p->type;
            }
            $this->refMasks[$fn->name] = $mask;
            $cut = \strpos($fn->name, '__');
            if ($cut > 0 && \in_array(true, $mask, true)) {
                // by-ref args of `$o->m(…)`, $this dropped ({@see \Compile\Mir\VecCopyOnAssign::$methodRefMasks})
                $m = \substr($fn->name, $cut + 2);
                /** @var bool[] $mm */
                $mm = $methodMasks[$m] ?? [];
                $skip = ($fn->params[0]->name ?? '') === 'this' ? 1 : 0;
                foreach ($mask as $pi => $br) {
                    if ($pi >= $skip && $br) { $mm[$pi - $skip] = true; }
                }
                $methodMasks[$m] = $mm;
            }
            $this->anyByRef = $this->anyByRef || \in_array(true, $mask, true);
            $this->paramTypes[$fn->name] = $ptypes;
        }
        // A by-value param handed on BY REF is written through, so the frame must
        // own it ({@see \Compile\Mir\VecCopyOnAssign::passedByRef}).
        \Compile\Mir\VecCopyOnAssign::$refMasks = $this->refMasks;
        \Compile\Mir\VecCopyOnAssign::$methodRefMasks = $methodMasks;
        // method name → SOME declaring function, for an interface-typed
        // receiver. Keyed off the FIRST `__` so `C____construct` reads back as
        // `__construct` rather than `construct`.
        $this->anyDeclarer = [];
        $this->allDeclarers = [];
        foreach ($this->refMasks as $fname => $unused) {
            $i = \strpos($fname, '__');
            if ($i === false) { continue; }
            $m = \substr($fname, $i + 2);
            if ($m === '') { continue; }
            $this->allDeclarers[$m][] = $fname;
            if (isset($this->anyDeclarer[$m])) { continue; }
            $this->anyDeclarer[$m] = $fname;
        }
        $this->closureCaptures = $module->closureCaptures;
        $this->closureRefUnion = \Compile\Mir\FunctionSignatures::closureRefUnion(
            $module->functions, $module->closureCaptures);
        $union = 0;
        if (\Manticore\CompileArgs::$backend === 'native') {
            $union = $this->closureRefUnion;
            foreach ([$this->refMasks, $methodMasks] as $masks) {
                foreach ($masks as $mask) {
                    foreach ($mask as $i => $byRef) {
                        if ($byRef && $i < 63) { $union |= 1 << $i; }
                    }
                }
            }
        }
        \Compile\Mir\VecCopyOnAssign::$dynRefUnion = $union;
        $this->internalClo = [];
        do {
            $grew = false;
            foreach ($module->functions as $fn) {
                if (!$this->internal($fn)) { continue; }
                /** @var Node[] $st */
                $st = [$fn->body];
                while ($st !== []) {
                    $x = \array_pop($st);
                    if ($x instanceof \Compile\Mir\Closure_ && !isset($this->internalClo['__closure_' . (string)$x->id])) {
                        $this->internalClo['__closure_' . (string)$x->id] = true;
                        $grew = true;
                    }
                    foreach (Walk::children($x) as $c) { if ($c !== null) { $st[] = $c; } }
                }
            }
        } while ($grew);
        $this->fnRefUnion = 0;
        $this->methRefUnion = 0;
        $this->closureFromAny = false;
        foreach ($module->functions as $fn) {
            if ($fn->name === '__mc_closure_from') { $this->closureFromAny = true; }
            if ($this->internal($fn) || $fn->isExtern || isset($module->closureCaptures[$fn->name])) { continue; }
            $meth = $fn->params !== [] && $fn->params[0]->name === 'this';
            foreach ($fn->params as $pi => $p) {
                if (!$p->byRef || $pi > 63) { continue; }
                if ($meth) { $this->methRefUnion = $this->methRefUnion | (1 << ($pi - 1)); }
                elseif ($pi <= 62) { $this->fnRefUnion = $this->fnRefUnion | (1 << $pi); }
            }
        }
        $this->closureProps = [];
        $this->mixedProps = [];
        $this->arrayProps = [];
        $this->classParent = [];
        $this->propDeclarers = [];
        foreach ($module->classes as $cname => $cd) {
            foreach ($cd->propertyMeta as $pn => $pm) {
                $this->propDeclarers[(string)$pn][] = (string)$cname;
                if ($pm->typeHint === '' || $pm->typeHint === 'mixed') { $this->mixedProps[$cname . '::' . $pn] = true; }
                if (self::bindsArray($module->classes, $cd, (string)$pn)) {
                    $this->arrayProps[$cname . '::' . $pn] = $pm->visibility === 'private' || $pm->visibility === 'protected' ? $pm->visibility . ' ' . $pm->declaringClass : '';
                }
                if (\strtolower(\ltrim($pm->typeHint, '?\\')) === 'closure') { $this->closureProps[(string)$pn][(string)$cname] = true; }
            }
            $this->classParent[$cname] = $cd->parent;
        }

        $this->storedElems = false;
        $this->computeRefStoring($module);
        $this->storedProps = [];
        $this->storedPropKeys = [];
        $this->elemPropKeys = [];
        $this->dynRefKeys = [];
        foreach ($module->functions as $fn) {
            $this->vivifyFunction($fn, $module);
        }
        $module->refElemProps = $this->elemPropKeys;
        $module->dynRefProps = $this->dynRefKeys;
        $module->refStoredPropNames = $this->storedProps;
        $module->refStoredProps = $this->storedPropKeys;
        foreach ($module->functions as $fn) {
            foreach ($fn->params as $pi => $p) {
                $p->refKept = $this->refStoring[$fn->name][$pi] ?? false;
            }
        }
        $module->hasRefStoredElems = $this->storedElems;
        if ($this->storedProps !== [] || $this->storedElems) { $module->hasRefCells = true; }
        $module->markPassApplied(self::NAME);
        return $module;
    }

    /**
     * A by-ref param whose callee STORES a reference to it — `$this->refs[$k] =
     * &$v`, `use (&$v)` (a closure may outlive the call), the same through a
     * `$r = &$v` alias, or handing it on to a param that does. The reference
     * outlives the callee, so the CALLER's local must own a counted box rather
     * than a stack slot: {@see vivifyFunction} makes each such local a ref-cell
     * target.
     *
     * CONSERVATIVE by construction. A dispatched call (`$o->m($x)`, `static::m`)
     * asks every holder of the method NAME — the resolved declarer may be
     * overridden, and an interface receiver names no body at all — and a call
     * whose target is chosen at run time (a closure value, a callable, a
     * function name in a variable) asks every function of the module. A miss is
     * not a crash ({@see EmitLlvmObjects::emitRefCell} boxes a copy of what it
     * cannot share), but the holder would then not see the caller's later
     * writes; a false hit only costs the caller's local its box.
     */
    private function computeRefStoring(Module $module): void
    {
        $this->refStoring = [];
        $this->argBase = [];
        $this->fccShim = [];
        $any = false;
        foreach ($module->functions as $fn) {
            if ($fn->fccMethod !== '') { $this->fccShim[$fn->name] = $fn->fccMethod; }
            $np = \count($fn->params);
            $cap = $this->closureCaptures[$fn->name] ?? -1;
            $this->argBase[$fn->name] = $cap >= 0 ? $cap : (($np > 0 && $fn->params[0]->name === 'this') ? 1 : 0);
            $req = 0;
            foreach ($fn->params as $ri => $rp) {
                if (!$rp->variadic && $rp->default === null) { $req = $ri + 1; }
            }
            $this->arity[$fn->name] = $req - $this->argBase[$fn->name];
            $idx = $this->byRefParamIdx($fn);
            if (\count($idx) === 0) { continue; }
            foreach (\Compile\Native\NativeLib::kept($fn->name) as $pi) {
                // (a linked library's function: its body is not here)
                $this->refStoring[$fn->name][$pi] = true;
                $any = true;
            }
            $names = [];
            $this->refCellSources($fn->body, $names);
            $names = \Compile\Mir\LocalSlots::closeRefCellsOverAliases($fn->body, $names);
            foreach ($names as $nm => $unused) {
                if (!isset($idx[$nm])) { continue; }
                $this->refStoring[$fn->name][$idx[$nm]] = true;
                $any = true;
            }
        }
        $this->rebuildStoringUnions();
        $dyn = ($this->closureRefUnion | $this->fnRefUnion | $this->methRefUnion) !== 0;
        if (!$any && !$dyn) { return; }
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($module->functions as $fn) {
                $idx = $this->byRefParamIdx($fn);
                if (\count($idx) === 0) { continue; }
                $this->candidates = [];
                $this->holds = [];
                $this->slotHolds = [];
                $this->defined = DefinedLocals::collect($fn);
                $this->internalFn = $this->internal($fn);
                $this->walk($fn->body);
                // a by-ref param handed on to a dynamic call's by-ref slot: the target may keep it or write another
                // type into it, so its callers hand a box of a cell (a stack slot of the front end's type cannot retype)
                foreach ($this->slotHolds as $nm => $unused) { $this->holds[$nm] = true; }
                foreach ($this->holds as $nm => $unused) {
                    if (!isset($idx[$nm]) || ($this->refStoring[$fn->name][$idx[$nm]] ?? false)) { continue; }
                    $this->refStoring[$fn->name][$idx[$nm]] = true;
                    $changed = true;
                }
            }
            if ($changed) { $this->rebuildStoringUnions(); }
        }
        if (\getenv('MANTICORE_REFSTORE_TRACE') === '1') {
            // debug: the functions whose by-ref parameters keep a reference (they make dynamic calls hold their arguments)
            foreach ($this->refStoring as $fname => $per) {
                \fwrite(\STDERR, 'refstore: ' . $fname . ' ' . \implode(',', \array_keys($per)) . "\n");
            }
        }
    }

    /** @return array<string, int> by-ref param name → its parameter index */
    private function byRefParamIdx(FunctionDef $fn): array
    {
        $idx = [];
        $pi = 0;
        foreach ($fn->params as $p) {
            if ($p->byRef) { $idx[$p->name] = $pi; }
            $pi = $pi + 1;
        }
        return $idx;
    }

    /** {@see $storingByMethod} and {@see $storingAny} from {@see $refStoring}, by argument position. */
    private function rebuildStoringUnions(): void
    {
        $this->storingByMethod = [];
        $this->storingAny = [];
        $this->storingArity = [];
        foreach ($this->refStoring as $fname => $per) {
            $base = $this->argBase[$fname] ?? 0;
            $i = \strpos($fname, '__');
            $m = $i === false ? '' : \substr($fname, $i + 2);
            foreach ($per as $pi => $on) {
                if (!$on) { continue; }
                $ai = $pi - $base;
                if ($ai < 0) { continue; }
                $this->storingAny[$ai] = true;
                $this->storingArity[$ai][] = $this->arity[$fname] ?? 0;
                if ($m !== '') { $this->storingByMethod[$m][$ai] = true; }
            }
        }
    }

    /** Does the by-ref param `$pi` of `$fnName` — or, for a dispatched `$method`, of any holder of it — keep a reference? */
    private function storesAt(string $fnName, int $pi, string $method): bool
    {
        if ($this->refStoring[$fnName][$pi] ?? false) { return true; }
        if ($method === '') { return false; }
        return $this->storingByMethod[$method][$pi - ($this->argBase[$fnName] ?? 0)] ?? false;
    }

    /**
     * Mark every bare local at an argument position SOME function of the module
     * stores a reference to: the call's target is chosen at run time.
     *
     * @param Node[] $args
     */
    /*
     * `$this` is never a reference target: php hands it to a by-ref parameter as a temporary, so a callee
     * that keeps the reference keeps it to that temporary. Holding it made `$this` a ref-cell local (a cell)
     * for the whole frame, the receiver of every `$this->m(...)` lost its class, and each argument of those
     * calls was then treated as by-ref (OwnershipFlow) — the pack of Model::__call was released twice.
     */
    private function holdAnyStoring(array $args): void
    {
        // prelude / stdlib callers pass values (as {@see holdRefSlots})
        if ($this->storingAny === [] || $this->internalFn) { return; }
        $n = \count($args);
        $ai = 0;
        foreach ($args as $a) {
            $slot = $ai;
            $ai = $ai + 1;
            // a function requiring more arguments than the call passes is no target (php: an ArgumentCountError)
            $fits = false;
            foreach ($this->storingArity[$slot] ?? [] as $min) {
                if ($n >= $min) { $fits = true; break; }
            }
            if (!$fits) { continue; }
            if (!($this->storingAny[$slot] ?? false)) { continue; }
            if ($a->kind === Node::KIND_DYN_PROP) {
                $this->byRefDynProp($a);
                continue;
            }
            if ($a->kind === Node::KIND_ARRAY_ACCESS) {
                $this->asArrayAccess($a)->refStored = true;
                $this->storedElems = true;
                continue;
            }
            if ($a->kind === Node::KIND_PROPERTY_ACCESS) {
                $this->storeProp($this->asPropAccess($a));
                continue;
            }
            if ($a->kind !== Node::KIND_LOAD_LOCAL || $this->asLoadLocal($a)->name === 'this') { continue; }
            $this->holds[$this->asLoadLocal($a)->name] = true;
        }
    }

    /**
     * A property handed to a callee that keeps a reference to it is promoted to a
     * ref cell BY NAME ({@see Module::$refStoredPropNames}); a receiver of known
     * class also retypes the slot to a cell ({@see Module::$refStoredProps}) — a
     * TYPED property has no other repr that can hold the REF cell (#353).
     */
    private function storeProp(\Compile\Mir\PropertyAccess_ $pa): void
    {
        $this->storedProps[$pa->property] = true;
        $cls = $pa->object->type->class ?? '';
        if ($cls !== '') { $this->storedPropKeys[$cls . '::' . $pa->property] = true; }
    }

    /**
     * `$o->$name = &$v` may rebind any property the receiver's run-time class has, so each untyped / `mixed` one is a
     * ref-cell slot as under a static `$o->p = &$v`; an unknown receiver may be any class. A typed one keeps its
     * repr: retyping every typed slot, prelude classes' included, breaks the code that writes them raw.
     */
    private function storeDynProp(string $cls): void
    {
        foreach ($this->propDeclarers as $prop => $declarers) {
            foreach ($declarers as $c) {
                $up = $c;
                while ($cls !== '' && $up !== $cls && $up !== '') { $up = $this->classParent[$up] ?? ''; }
                if ($up === '' || !isset($this->mixedProps[$c . '::' . $prop])) { continue; }
                $this->storedProps[$prop] = true;
                $this->storedPropKeys[$c . '::' . $prop] = true;
            }
        }
    }

    /**
     * May a by-ref foreach over a computed name bind property `$prop` of `$cd`: one whose hint admits an array? Those
     * the runtime's own classes declare are not php's (`Exception::$traceArgs`), and the runtime writes them raw.
     * @param array<string, \Compile\Mir\ClassDef> $classes
     */
    public static function bindsArray(array $classes, \Compile\Mir\ClassDef $cd, string $prop): bool
    {
        $pm = $cd->propertyMeta[$prop] ?? null;
        if ($pm === null || $pm->isStatic) { return false; }
        $of = $classes[$pm->declaringClass] ?? $cd;
        if ($of->isPreludeClass || $of->isInternal) { return false; }
        $h = \strtolower($pm->typeHint);
        return $h === '' || $h === 'mixed' || \str_contains($h, 'array') || \str_contains($h, 'iterable');
    }

    /**
     * `$t = &$o->$name` of a by-ref foreach may bind any array property of a class the receiver can hold ('' = any), and
     * its elements become references: every class sharing such a slot keeps cells in it. One the function may not see is
     * out of reach.
     */
    private function bindDynProp(string $cls): void
    {
        /** @var array<string, bool> $slots topmost declarer of a reached slot */
        $slots = [];
        foreach ($this->arrayProps as $key => $decl) {
            $cut = (int)\strpos($key, '::');
            $c = \substr($key, 0, $cut);
            if ($cls !== '' && !$this->extendsOrIs($c, $cls)) { continue; }
            if ($decl !== '') {
                $sp = (int)\strpos($decl, ' ');
                $of = \substr($decl, $sp + 1);
                if ($this->fnClass !== $of && (\substr($decl, 0, $sp) === 'private'
                    || (!$this->extendsOrIs($this->fnClass, $of) && !$this->extendsOrIs($of, $this->fnClass)))) { continue; }
            }
            $slots[$this->slotTop($c, \substr($key, $cut + 2))] = true;
        }
        foreach ($this->arrayProps as $key => $unused) {
            $cut = (int)\strpos($key, '::');
            if (!isset($slots[$this->slotTop(\substr($key, 0, $cut), \substr($key, $cut + 2))])) { continue; }
            if (isset($this->mixedProps[$key])) { $this->storedPropKeys[$key] = true; }
            $this->elemPropKeys[$key] = true;
            $this->dynRefKeys[$key] = true;
        }
    }

    private function extendsOrIs(string $c, string $of): bool
    {
        for ($g = 0; $g < 64 && $c !== ''; $g = $g + 1) {
            if ($c === $of) { return true; }
            $c = $this->classParent[$c] ?? '';
        }
        return false;
    }

    /** `Top::prop`: the topmost ancestor of `$c` that has `$prop` too. */
    private function slotTop(string $c, string $prop): string
    {
        for ($g = 0; $g < 64; $g = $g + 1) {
            $up = $this->classParent[$c] ?? '';
            if ($up === '' || !isset($this->arrayProps[$up . '::' . $prop])) { break; }
            $c = $up;
        }
        return $c . '::' . $prop;
    }

    /** `f($o->$name)` by reference binds any property of the class ({@see storeDynProp}); only a known class. */
    private function byRefDynProp(Node $a): void
    {
        $cls = Walk::children($a)[0]->type->class ?? '';
        if ($cls !== '' && !$this->internalFn) { $this->storeDynProp($cls); }
    }

    /**
     * The statements raising php's Error before `$obj->$name` is bound by reference, for every readonly or hooked
     * property a receiver of class `$cls` ('' = any) may hold under that name. Shared by both backends.
     *
     * @param array<string, \Compile\Mir\ClassDef> $classes
     * @return \Compile\Mir\If_[]
     */
    public static function dynRefGuards(array $classes, string $cls, Node $obj, Node $name): array
    {
        $isA = static function (string $c, string $of) use ($classes): bool {
            for ($g = 0; $g < 64 && $c !== ''; $g = $g + 1) {
                if ($c === $of) { return true; }
                $c = isset($classes[$c]) ? $classes[$c]->parent : '';
            }
            return false;
        };
        $out = [];
        foreach ($classes as $k => $cd) {
            $k = (string)$k;
            if ($cls !== '' && !$isA($k, $cls) && !$isA($cls, $k)) { continue; }
            foreach ($cd->propertyNames as $p) {
                $p = (string)$p;
                if (isset($cd->propertyMeta[$p]) && $cd->propertyMeta[$p]->declaringClass !== $k) { continue; }
                if ($cd->propertyReadonly[$p] ?? false) { $msg = 'Cannot indirectly modify readonly property ' . $k . '::$' . $p; }
                elseif (($cd->propHooks[$p] ?? []) !== []) { $msg = 'Indirect modification of ' . $k . '::$' . $p . ' is not allowed'; }
                else { continue; }
                $throw = new \Compile\Mir\Throw_(new \Compile\Mir\NewObj('Error', [
                    new \Compile\Mir\StringConst($msg, Type::string_()),
                    new \Compile\Mir\IntConst(0, Type::int_()),
                    new NullConst(Type::obj('Throwable')),
                ], Type::obj('Error')), Type::void());
                $is = new \Compile\Mir\If_(new \Compile\Mir\Instanceof_($obj, $k), new \Compile\Mir\Block([$throw], Type::void()), null);
                $out[] = new \Compile\Mir\If_(new \Compile\Mir\Cmp($name, new \Compile\Mir\StringConst($p, Type::string_()), '==='),
                    new \Compile\Mir\Block([$is], Type::void()), null);
            }
        }
        return $out;
    }

    /**
     * Element arguments of a dynamic call rooted at an array property: a run-time target may take them by reference
     * ({@see elemProp}). Records only; answers false.
     * @param Node[] $args
     */
    private function dynElemProps(array $args): bool
    {
        foreach ($args as $a) {
            if ($a->kind === Node::KIND_ARRAY_ACCESS) {
                $this->elemProp($a);
            }
        }
        return false;
    }

    /** Some function of the module has a by-ref parameter. */
    private bool $anyByRef = false;

    /** An element of an array property of known class handed by reference: {@see Module::$refElemProps}. */
    private function elemProp(Node $a): void
    {
        $b = $a;
        $guard = 0;
        while ($b->kind === Node::KIND_ARRAY_ACCESS && $guard < 16) { $b = $this->asArrayAccess($b)->array; $guard = $guard + 1; }
        if ($b->kind !== Node::KIND_PROPERTY_ACCESS) { return; }
        $pa = $this->asPropAccess($b);
        $cls = $pa->object->type->class ?? '';
        if ($cls !== '') { $this->elemPropKeys[$cls . '::' . $pa->property] = true; return; }
        // an erased receiver: whichever class it holds, that class's slot takes the element reference
        foreach ($this->propDeclarers[$pa->property] ?? [] as $c) { $this->elemPropKeys[$c . '::' . $pa->property] = true; }
    }

    /** @var array<string, bool> `Class::prop` declared untyped or `mixed` */
    private array $mixedProps = [];

    /** @var array<string, string[]> property name → the classes declaring it */
    private array $propDeclarers = [];

    /** @var array<string, bool> {@see Module::$refElemProps} */
    private array $elemPropKeys = [];

    /** @var array<string, bool> {@see Module::$dynRefProps} */
    private array $dynRefKeys = [];

    /** @var array<string, string> `Class::prop` that may hold an array → `private C` / `protected C` (its declaring class), '' if public */
    private array $arrayProps = [];

    /** The class of the method being walked, '' in a function. */
    private string $fnClass = '';

    /** @param Node[] $args */
    private function holdShimArgs(string $method, array $args): void
    {
        $ai = 0;
        foreach ($args as $a) {
            $slot = $ai;
            $ai = $ai + 1;
            if (!($this->storingByMethod[$method][$slot] ?? false)) { continue; }
            // The same argument shapes {@see holdAnyStoring} hands over boxed.
            if ($a->kind === Node::KIND_DYN_PROP) {
                $this->byRefDynProp($a);
                continue;
            }
            if ($a->kind === Node::KIND_ARRAY_ACCESS) {
                $this->asArrayAccess($a)->refStored = true;
                $this->storedElems = true;
                continue;
            }
            if ($a->kind === Node::KIND_PROPERTY_ACCESS) {
                $this->storeProp($this->asPropAccess($a));
                continue;
            }
            if ($a->kind !== Node::KIND_LOAD_LOCAL) { continue; }
            $name = $this->asLoadLocal($a)->name;
            if ($name === 'this') { continue; }
            $this->holds[$name] = true;
            if (!isset($this->candidates[$name])) { $this->candidates[$name] = Type::cell(); }
        }
    }

    /** @param array<string, true> $out locals a `&` cell or a by-ref closure capture takes */
    private function refCellSources(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_REF_CELL) {
            $kids = Walk::children($n);
            if ($kids[0]->kind === Node::KIND_LOAD_LOCAL) { $out[$this->asLoadLocal($kids[0])->name] = true; }
            return;
        }
        if ($n->kind === Node::KIND_CLOSURE) {
            $cl = $this->asClosure($n);
            $ci = 0;
            foreach ($cl->captures as $c) {
                if (($cl->captureByRef[$ci] ?? false) && $c->kind === Node::KIND_LOAD_LOCAL) {
                    $out[$this->asLoadLocal($c)->name] = true;
                }
                $ci = $ci + 1;
            }
        }
        foreach (Walk::children($n) as $c) { $this->refCellSources($c, $out); }
    }
    private function vivifyFunction(FunctionDef $fn, Module $module): void
    {
        $this->defined = DefinedLocals::collect($fn);
        $this->candidates = [];
        $this->internalFn = $this->internal($fn);
        $this->fnClass = $fn->params !== [] && $fn->params[0]->name === 'this' ? ($fn->params[0]->type->class ?? '') : '';
        $this->autoviv = [];
        $this->holds = [];
        $this->slotHolds = [];
        $this->reads = [];
        $this->written = [];
        $this->early = [];
        foreach ($fn->params as $p) { $this->written[$p->name] = true; }
        $this->walk($fn->body);
        if ($this->slotHolds !== []) {
            // a by-ref foreach variable is rebound to each element slot: it is a reference already
            foreach ($this->refForeachVars($fn->body) as $fv => $unusedF) { unset($this->slotHolds[$fv]); }
            foreach ($this->slotHolds as $sh => $unusedS) { $this->holds[$sh] = true; }
            $this->rebindForeachVars($fn->body);
        }
        /** @var array<string, bool> $undef */
        $undef = [];
        foreach ($this->reads as $rname => $unusedR) {
            if ($rname !== 'this' && !isset($this->defined[$rname])) { $undef[$rname] = true; }
        }
        if (\count($this->candidates) === 0 && \count($this->autoviv) === 0 && \count($this->holds) === 0
            && \count($undef) === 0) { return; }

        // A `global $x` name in __main writes through `@g_x`, not a stack slot
        // ({@see EmitLlvmModule}), so an init here would neither create the
        // slot the by-ref path needs nor mean what it says.
        $skip = [];
        if ($fn->name === '__main') {
            foreach ($module->globalVarNames as $gname) { $skip[$gname] = true; }
        }

        $inits = [];
        foreach ($this->candidates as $name => $declared) {
            if (isset($skip[$name])) { continue; }
            if (isset($this->defined[$name])) {
                // `$x = null; f($x);` is the same out-parameter idiom spelled
                // with an explicit initialiser, and it was broken the same way:
                // the slot types `null`, every read of it folds to NULL, and
                // the callee's write is invisible to the type system. Seed the
                // declared type onto that init — but ONLY when every definition
                // is a null, so a real value is never retyped out from under
                // its own stores.
                $this->retypeNullInits($fn->body, $name, $declared);
                if (!isset($this->early[$name])) { continue; }
                // `fill($m); read $m;` on one path, `$m = …` on another: no store reaches that read, so the
                // local is php's null there and needs the entry init, a cell (the callee and the stores differ)
                $declared = Type::cell();
            }
            $init = new StoreLocal($name, new NullConst(Type::null_()), $declared);
            $init->declaredType = $declared;
            $init->outParamInit = true;
            $inits[] = $init;
        }
        // php creates an ARRAY here, not NULL, and the element type is whatever
        // the appends put in it — so this is the ordinary `$x = [];` a
        // programmer would have written, left for InferTypes to shape.
        foreach ($this->autoviv as $name => $unusedAv) {
            if (isset($skip[$name]) || isset($this->defined[$name])
                || isset($this->candidates[$name])) { continue; }
            $inits[] = new StoreLocal($name, new \Compile\Mir\ArrayLit([], Type::unknown()), Type::unknown());
        }
        // A local read but written NOWHERE in the function — a template that
        // reads what its includer would have set (`if (!empty($notices))`), dead
        // code on this program's paths. php reads NULL; so does a local undefined
        // on one path only, which is what this makes it.
        foreach ($undef as $uname => $unusedU) {
            if (isset($skip[$uname]) || isset($this->candidates[$uname]) || isset($this->autoviv[$uname])) { continue; }
            $inits[] = new StoreLocal($uname, new NullConst(Type::null_()), Type::null_());
        }
        // A local a callee keeps a reference to is a ref-cell target for its whole
        // frame: the frame owns a counted box, and the callee's stored REF cell
        // shares it. The statement only TAKES the reference (no effect at entry);
        // the ref-cell collectors do the rest ({@see LocalSlots::collectRefCellTargets}).
        // A by-ref param forwarded on already holds the caller's box (or slot).
        $byRefParams = [];
        /** @var array<string, Type> $valParams */
        $valParams = [];
        foreach ($fn->params as $p) {
            if ($p->byRef) { $byRefParams[$p->name] = true; } else { $valParams[$p->name] = $p->type; }
        }
        foreach ($this->holds as $hname => $unusedH) {
            if (isset($skip[$hname]) || isset($byRefParams[$hname])) { continue; }
            if (isset($valParams[$hname]) && $valParams[$hname]->kind !== Type::KIND_CELL
                && $valParams[$hname]->kind !== Type::KIND_UNKNOWN) {
                // a typed by-value param a dynamic target may retype, or one a callee keeps a reference to (a dynamic
                // call whose possible targets include a storing one: symfony Container::make's `$container`): its raw
                // value boxed into the cell slot first (what a by-ref capture of a param gets)
                $bb = new StoreLocal($hname, new \Compile\Mir\LoadLocal($hname, $valParams[$hname]), Type::cell());
                $bb->declaredType = Type::cell();
                $inits[] = $bb;
            }
            $inits[] = new \Compile\Mir\RefCell_(new \Compile\Mir\LoadLocal($hname, Type::unknown()), Type::cell());
            $module->hasRefCells = true;
        }
        if (\count($inits) === 0) { return; }
        $fn->body->stmts = \array_merge($inits, $fn->body->stmts);
    }

    /**
     * Seed `$declared` onto every `$name = null` init in the body, when that is
     * the ONLY way the local is written. Bails on the first store of anything
     * else — a local that carries a real value keeps the type its own stores
     * give it.
     */
    private function retypeNullInits(Node $body, string $name, Type $declared): void
    {
        $this->nullInits = [];
        $this->nullInitName = $name;
        $this->nullInitOk = true;
        // `$pipes = []; proc_open(…, $pipes)`: an empty array init is the same idiom when the parameter names its
        // element type and nothing else writes the local's elements (the callee's write is the only evidence)
        $this->nullInitArr = $declared->isArray() && $declared->element !== null && $declared->element->kind !== Type::KIND_UNKNOWN;
        $this->nullInitSawArr = false;
        $this->nullInitElemWrite = false;
        $this->scanNullInits($body);
        if (!$this->nullInitOk || \count($this->nullInits) === 0 || ($this->nullInitSawArr && $this->nullInitElemWrite)) { return; }
        foreach ($this->nullInits as $sl) { $sl->declaredType = $declared; }
    }

    /** @var StoreLocal[] */
    private array $nullInits = [];
    private string $nullInitName = '';
    private bool $nullInitOk = true;
    private bool $nullInitArr = false;
    private bool $nullInitSawArr = false;
    private bool $nullInitElemWrite = false;

    private function scanNullInits(Node $n): void
    {
        if ($n->kind === Node::KIND_STORE_LOCAL) {
            $sl = $this->asStoreLocal($n);
            if ($sl->name === $this->nullInitName) {
                if ($sl->value->kind === Node::KIND_NULL_CONST) { $this->nullInits[] = $sl; }
                elseif ($this->nullInitArr && $sl->value->kind === Node::KIND_ARRAY_LIT && Walk::children($sl->value) === []) { $this->nullInits[] = $sl; $this->nullInitSawArr = true; }
                else { $this->nullInitOk = false; }
            }
        }
        // Any OTHER way of writing THIS local means it is not a plain
        // null-initialised out-var.
        $k = $n->kind;
        if ($k === Node::KIND_FOREACH) {
            $fe = $this->asForeach($n);
            if ($fe->valueVar === $this->nullInitName || $fe->keyVar === $this->nullInitName) {
                $this->nullInitOk = false;
            }
        } elseif ($k === Node::KIND_INCDEC) {
            if ($n->name === $this->nullInitName) { $this->nullInitOk = false; }
        } elseif ($k === Node::KIND_REF_ALIAS || $k === Node::KIND_REF_BIND
            || $k === Node::KIND_REF_ADDR) {
            if ($n->target === $this->nullInitName) { $this->nullInitOk = false; }
        } elseif ($k === Node::KIND_STATIC_LOCAL_DECL) {
            if ($n->name === $this->nullInitName) { $this->nullInitOk = false; }
        } elseif ($k === Node::KIND_STORE_ELEMENT && $this->nullInitArr) {
            $base = Walk::children($n)[0];
            while ($base->kind === Node::KIND_ARRAY_ACCESS) { $base = Walk::children($base)[0]; }
            if ($base->kind === Node::KIND_LOAD_LOCAL && $this->asLoadLocal($base)->name === $this->nullInitName) { $this->nullInitElemWrite = true; }
        }
        foreach (Walk::children($n) as $c) { $this->scanNullInits($c); }
    }

    private function walk(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_LOAD_LOCAL) { $this->reads[$this->asLoadLocal($n)->name] = true; }
        if ($k === Node::KIND_STORE_DYN_PROP && !$this->internalFn) {
            $dp = $this->asStoreDynProp($n);
            if ($dp->value->kind === Node::KIND_REF_CELL) { $this->storeDynProp($dp->object->type->class ?? ''); }
        }
        if ($n instanceof \Compile\Mir\RefAddr_ && $n->lvalue instanceof \Compile\Mir\DynProp_) {
            $this->bindDynProp($n->lvalue->object->type->class ?? '');
        }
        if ($k === Node::KIND_CALL) {
            $c = $this->asCall($n);
            $this->scanArgs($c->function, $c->args, 0);
        } elseif ($k === Node::KIND_STATIC_CALL) {
            // A selfish instance call prepends `$this` at lowering, so the
            // static form indexes from 0 like a free call.
            $sc = $this->asStaticCall($n);
            $this->scanArgs($this->resolveMethodFn($sc->class, $sc->method), $sc->args, 0, $sc->method);
        } elseif ($k === Node::KIND_NEW_OBJ) {
            $no = $this->asNewObj($n);
            $cur = $no->class;
            $ctor = $cur . '____construct';
            for ($g = 0; $g < 64 && $cur !== '' && !isset($this->refMasks[$cur . '____construct']); $g = $g + 1) {
                $cur = $this->classParent[$cur] ?? '';
            }
            if ($cur !== '' && isset($this->refMasks[$cur . '____construct'])) { $ctor = $cur . '____construct'; }
            $this->scanArgs($ctor, $no->args, 1);
        } elseif ($k === Node::KIND_METHOD_CALL) {
            $mc = $this->asMethodCall($n);
            $recv = $mc->object->type->class ?? '';
            $target = $recv === '' ? '' : $this->resolveMethodFn($recv, $mc->method);
            if ($recv === '' && $target === '') {
                // A union / erased receiver (`PDOStatement|false` out of prepare()): the emitter widens to
                // SOME declarer of the method, and so does this pass — otherwise the out-variable is never defined.
                $target = $this->anyDeclarer[$mc->method] ?? '';
            }
            // The one declarer picked for an erased receiver says nothing about the rest:
            // any holder of the name may be the one that keeps the reference.
            if ($recv === '') { $this->holdShimArgs($mc->method, $mc->args); }
            if ($target !== '') {
                $this->scanArgs($target, $mc->args, 1, $mc->method);
                if ($recv !== '' && !$this->declaredInAncestry($recv, $mc->method)) {
                    // an interface receiver: whichever implementation runs may be the one that keeps the reference
                    foreach ($this->allDeclarers[$mc->method] ?? [] as $d) {
                        if ($d !== $target) { $this->scanArgs($d, $mc->args, 1, $mc->method); }
                    }
                }
            } elseif ($recv !== '') {
                // Nothing in this closed world declares the method — the class
                // lives in a package a lower tier does not include, or the
                // extension is absent. Same reasoning as an unknown free
                // function: the call cannot succeed, so its arguments'
                // definedness is not a property worth refusing the file over.
                // `$container->resolveEnvPlaceholders($n, null, $usedEnvs)` in
                // symfony/cache is a T3 collaborator seen from T2.
                $this->vivifyBareLocals($mc->args);
            }
        } elseif ($k === Node::KIND_STORE_ELEMENT) {
            // `$keys[] = $v` / `$keys['k'] = $v` on an UNDEFINED variable is
            // php's array auto-vivification: the append CREATES the array. Only
            // a bare local base counts — a property or nested chain has its own
            // rules. var-dumper's StubCaster::castEnum builds `$keys` this way
            // and then hands it to array_combine.
            $se = $this->asStoreElement($n);
            if ($se->array->kind === Node::KIND_LOAD_LOCAL) {
                $ll = $this->asLoadLocal($se->array);
                if (!isset($this->defined[$ll->name]) && !isset($this->autoviv[$ll->name])) {
                    $this->autoviv[$ll->name] = true;
                }
            }
        } elseif ($k === Node::KIND_CLOSURE) {
            // `use (&$x)` is the other by-ref position, and php treats it the
            // same way: the capture CREATES the variable, so an undefined one
            // costs nothing. symfony/finder's SplFileInfo::getContents installs
            // `static function ($type, $msg) use (&$error) {...}` and reads
            // `$error` back only when the read actually failed.
            //
            // Only the UNDEFINED case is claimed. A capture of a local that
            // already has stores keeps whatever type they give it — the working
            // `$e = null; … use (&$e)` shape must not shift underneath itself.
            $cl = $this->asClosure($n);
            $ci = 0;
            foreach ($cl->captures as $c) {
                $byRef = $cl->captureByRef[$ci] ?? false;
                $ci = $ci + 1;
                if ($c->kind !== Node::KIND_LOAD_LOCAL) { continue; }
                $ll = $this->asLoadLocal($c);
                if (isset($this->defined[$ll->name]) || isset($this->candidates[$ll->name])) { continue; }
                // A BY-VALUE capture of a name the enclosing scope does not
                // have: php captures nothing and the closure's own assignment
                // creates its local. Capturing a NULL is the SAME THING — the
                // capture is by value, so the closure writes its own copy — and
                // it is what lets an arrow fn both assign and read a name the
                // outer frame never had:
                //   fn ($m) => ($parent = $c->getParentClass()) ? $parent->name : 'parent'
                // (symfony/var-exporter ProxyHelper::exportDefault). Deciding it
                // the other way round — asking whether the OUTER scope has the
                // variable — needs a local set lowering does not have, and
                // subtracting every assigned name instead was measured and is
                // too strong: the prelude's own sort() lost a real capture.
                //
                // UNKNOWN, not cell, for a by-ref capture: it packs the ADDRESS
                // and the closure writes through it raw (its param is cell-typed
                // only by the uniform closure ABI). A by-value one is NULL, the
                // `$x = null; fn () => …` spelling: an unknown seed left the
                // closure's slot unknown where its own store and the entry value
                // merge (`($c = f()) && in_array($v, $c, true)`, symfony's
                // Configuration), a join no representation answers. (`$this` of a
                // static scope stays unknown: a bind supplies the object.)
                $this->candidates[$ll->name] = $byRef || $ll->name === 'this' ? Type::unknown() : Type::null_();
            }
        } elseif ($k === Node::KIND_INVOKE) {
            $iv = $this->asInvoke($n);
            $cls = $iv->callee->type->class ?? '';
            if ($cls !== '' && isset($this->fccShim[$cls])) {
                // `$f = $o->m(...)` before ResolveMethodFcc gives the shim its
                // by-ref params: the invoke asks every holder of the method name.
                $this->holdShimArgs($this->fccShim[$cls], $iv->args);
            } elseif ($cls !== '' && isset($this->closureCaptures[$cls])) {
                $this->scanArgs($cls, $iv->args, $this->closureCaptures[$cls]);
            } elseif ($this->anyByRef && $this->dynElemProps($iv->args)) {
                // unreachable: dynElemProps only records (an element of an array property a run-time target may bind)
            } elseif ($this->closureRefUnion !== 0 && $this->isErasedCallee($iv->callee)) {
                $this->scanErasedArgs($iv->args);
                // a Closure-typed callee is a closure literal or a first-class callable (both in closureRefUnion); a named
                // function / method only through a run-time `Closure::fromCallable` / `$c(...)` of a value
                $named = $this->closureTyped($iv->callee) && !$this->closureFromAny ? 0 : ($this->fnRefUnion | $this->methRefUnion);
                $this->holdRefSlots($iv->args, $this->closureRefUnion | $named);
                $this->holdAnyStoring($iv->args);
            } elseif ($iv->callee->type->kind === Type::KIND_STRING) {
                // A callee that is a function NAME in a variable —
                // `$match = 'preg_match'; … $match($re, $s, $matches, …)`
                // (symfony/string AbstractUnicodeString::match). The target is
                // chosen at run time, so its by-ref mask is exactly as
                // unknowable as an undeclared callee's, and the same trade
                // applies: vivify the bare locals rather than refuse a legal
                // program. Without it `$matches` had no definition anywhere and
                // the whole compile unit died on
                // `MIR.verify: dangling local $matches read`.
                //
                // NOT folded into {@see isErasedCallee}: that predicate gates
                // the CLOSURE-union path, whose slot mask only describes
                // closures, and a string callee is never one.
                $this->vivifyBareLocals($iv->args);
                $this->holdRefSlots($iv->args, $this->fnRefUnion);
                $this->holdAnyStoring($iv->args);
            } else {
                // A dynamic method (`$o->$m($x)`), or an erased callee while no
                // closure takes anything by-ref: the target is chosen at run time.
                if ($this->isErasedCallee($iv->callee) && !($this->closureTyped($iv->callee) && !$this->closureFromAny)) { $this->holdRefSlots($iv->args, $this->fnRefUnion | $this->methRefUnion); }
                // an array callable (`[$o, 'm']`, `['C', 'm']`): an instance or a static method
                elseif ($iv->callee->type->kind === Type::KIND_ARRAY) { $this->holdRefSlots($iv->args, $this->fnRefUnion | $this->methRefUnion); }
                $this->holdAnyStoring($iv->args);
            }
        }
        if ($n instanceof \Compile\Mir\Foreach_) {
            $this->written[$n->valueVar] = true;
            if ($n->keyVar !== null) { $this->written[$n->keyVar] = true; }
        } elseif ($n instanceof \Compile\Mir\TryCatch_) {
            foreach ($n->catches as $c) { if ($c->var !== null) { $this->written[$c->var] = true; } }
        } elseif ($n instanceof \Compile\Mir\StaticLocalDecl_) {
            $this->written[$n->name] = true;
        } elseif ($n instanceof \Compile\Mir\RefAlias_ || $n instanceof \Compile\Mir\RefBind_ || $n instanceof \Compile\Mir\RefAddr_) {
            $this->written[$n->target] = true;
        }
        foreach (Walk::children($n) as $c) { $this->walk($c); }
        if ($k === Node::KIND_STORE_LOCAL) { $this->written[$this->asStoreLocal($n)->name] = true; }
    }

    /**
     * Record every bare local sitting at a by-ref parameter of `$fnName`.
     * `$base` is the callee's parameter index of argument 0 — 1 where the
     * receiver occupies `params[0]`, the capture count for a closure.
     *
     * @param Node[] $args
     */
    private function scanArgs(string $fnName, array $args, int $base, string $method = ''): void
    {
        if ($fnName === '') { return; }
        if (!isset($this->refMasks[$fnName])) {
            // A callee the program neither defines nor gets intrinsically — an
            // absent extension, `apcu_fetch($ids, $ok)` behind
            // `ApcuAdapter::isSupported()`. Its by-ref mask is unknowable, but
            // so is everything else about it: the call cannot succeed, and php
            // fails AT it rather than refusing the file. Vivify its bare locals
            // so a guarded, never-taken branch does not cost the whole program.
            // A typo'd argument to a real builtin still fails Verify — that is
            // what the isKnownFunction check preserves.
            if (\Analyze\Builtins::isKnownFunction($fnName)) { return; }
            $this->vivifyBareLocals($args);
            return;
        }
        $mask = $this->refMasks[$fnName];
        $ptypes = $this->paramTypes[$fnName];
        $ai = 0;
        foreach ($args as $a) {
            $pi = $base + $ai;
            $ai = $ai + 1;
            if (!($mask[$pi] ?? false)) { continue; }
            if ($a->kind === Node::KIND_DYN_PROP) {
                $this->byRefDynProp($a);
                continue;
            }
            if ($a->kind === Node::KIND_PROPERTY_ACCESS && $this->storesAt($fnName, $pi, $method)) {
                $this->storeProp($this->asPropAccess($a));
                continue;
            }
            if ($a->kind === Node::KIND_ARRAY_ACCESS && (isset($this->cellRefs[$fnName][$pi]) || $this->storesAt($fnName, $pi, $method))) {
                $this->asArrayAccess($a)->refStored = true;
                $this->storedElems = true;
                continue;
            }
            if ($a->kind === Node::KIND_ARRAY_ACCESS) {
                $this->elemProp($a);
                continue;
            }
            if ($a->kind !== Node::KIND_LOAD_LOCAL) { continue; }
            $ll = $this->asLoadLocal($a);
            if ($ll->name !== 'this' && $this->storesAt($fnName, $pi, $method)) { $this->holds[$ll->name] = true; }
            if (!isset($this->written[$ll->name])) { $this->early[$ll->name] = true; }
            if (isset($this->candidates[$ll->name])) { continue; }
            // an undefined variable is null, which such a parameter refuses (TypeError): a cell slot, so the
            // call site's own check sees the null instead of a zero of the parameter's type
            $this->candidates[$ll->name] = isset($this->nullRefused[$fnName][$pi]) ? Type::cell() : ($ptypes[$pi] ?? Type::unknown());
        }
    }

    /**
     * A callee with no statically known `__closure_N` — a `\Closure`-typed
     * property, a `callable` parameter, an element out of a `vec[cell]`. The
     * emitter recovers such a callee's by-ref mask at run time from its fn ptr
     * ({@see EmitLlvmCalls::closureRefMaskChain}); this pass has to agree that
     * the argument MIGHT be an out-parameter, or `Verify` rejects the program
     * before that machinery ever runs.
     *
     * A string-typed callee is a function NAME dispatch, and a `DynProp_` one a
     * dynamic method — both rebuild real call nodes per arm at emit time, so
     * neither is claimed here. Missing one stays loud.
     */
    private function isErasedCallee(Node $callee): bool
    {
        if ($callee->kind === Node::KIND_DYN_PROP) { return false; }
        $k = $callee->type->kind;
        if ($k === Type::KIND_STRING) { return false; }
        return $k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN || $k === Type::KIND_CLOSURE;
    }

    /** @var array<string, true> closures (`__closure_N`) prelude / stdlib code creates: internal code too */
    private array $internalClo = [];

    /** Prelude / stdlib code: the stdlib library build, the stdlib / prelude/native unit a native compile takes from source, a closure one of them creates. */
    private function internal(FunctionDef $fn): bool
    {
        return $fn->isPrelude || \str_contains($fn->file, 'Runtime/Stdlib/') || isset($this->internalClo[\explode('$', $fn->name)[0]])
            || \Compile\Native\StdlibSource::owns($fn->name);
    }

    private int $feRebind = 0;

    /**
     * A by-value foreach whose key / value variable is a {@see holdRefSlots} local (a ref cell for the frame): the loop
     * binds a fresh local and its body's first statement assigns it to the variable, through the ref cell like any
     * other store. Neither backend binds a loop variable through a box.
     */
    private function rebindForeachVars(Node $n): void
    {
        if ($n instanceof \Compile\Mir\Foreach_ && !$n->byRef) {
            /** @var StoreLocal[] $head */
            $head = [];
            if ($n->keyVar !== null && isset($this->slotHolds[$n->keyVar])) {
                $tmp = '__fe_rk' . (string)$this->feRebind++;
                $head[] = new StoreLocal($n->keyVar, new \Compile\Mir\LoadLocal($tmp, Type::unknown()), Type::unknown());
                $n->keyVar = $tmp;
            }
            if (isset($this->slotHolds[$n->valueVar])) {
                $tmp = '__fe_rv' . (string)$this->feRebind++;
                $head[] = new StoreLocal($n->valueVar, new \Compile\Mir\LoadLocal($tmp, Type::unknown()), Type::unknown());
                $n->valueVar = $tmp;
            }
            if ($head !== []) {
                foreach ($head as $h) { $h->line = $n->body->line; }
                $n->body->stmts = \array_merge($head, $n->body->stmts);
            }
        }
        foreach (Walk::children($n) as $c) { if ($c !== null) { $this->rebindForeachVars($c); } }
    }

    /** @return array<string, true> the value variables of every by-reference foreach in `$n` */
    private function refForeachVars(Node $n): array
    {
        /** @var array<string, true> $out */
        $out = [];
        /** @var Node[] $st */
        $st = [$n];
        while ($st !== []) {
            $x = \array_pop($st);
            if ($x instanceof \Compile\Mir\Foreach_ && $x->byRef) { $out[$x->valueVar] = true; }
            foreach (Walk::children($x) as $c) { if ($c !== null) { $st[] = $c; } }
        }
        return $out;
    }

    /**
     * A defined local at a slot some closure takes by reference, handed to an erased callee: php may bind it by
     * reference and the target may write another type into it (php retypes the variable), keep it (a capture, a
     * static) or throw after writing. It lives in a ref cell for its whole frame ({@see vivifyFunction}'s holds), so
     * every one of those is the variable's. Only the slots `$mask` names (closures' {@see closureRefUnion}, named
     * functions' {@see fnRefUnion}), and not in prelude code (internal callers pass values).
     *
     * @param Node[] $args
     */
    private function holdRefSlots(array $args, int $mask): void
    {
        if ($this->internalFn || $mask === 0) { return; }
        $ai = 0;
        foreach ($args as $a) {
            $slot = $ai;
            $ai = $ai + 1;
            if ($slot > 62 || ($mask & (1 << $slot)) === 0) { continue; }
            if ($a->kind === Node::KIND_ARRAY_ACCESS) {
                // an element: its array becomes a cell channel, the target binds the element's box
                $this->asArrayAccess($a)->refStored = true;
                $this->storedElems = true;
                continue;
            }
            if ($a->kind !== Node::KIND_LOAD_LOCAL || $this->asLoadLocal($a)->name === 'this') { continue; }
            if (isset($this->defined[$this->asLoadLocal($a)->name])) { $this->slotHolds[$this->asLoadLocal($a)->name] = true; }
        }
    }

    /**
     * Bare locals at a call slot SOME closure in the module declares by-ref.
     * The union is the gate: it is 0 for any program that never writes a by-ref
     * closure parameter, so a mistyped variable there still fails `Verify`
     * rather than quietly becoming NULL.
     *
     * @param Node[] $args
     */
    private function scanErasedArgs(array $args): void
    {
        $ai = 0;
        foreach ($args as $a) {
            $slot = $ai;
            $ai = $ai + 1;
            if ($slot > 62 || ($this->closureRefUnion & (1 << $slot)) === 0) { continue; }
            if ($a->kind !== Node::KIND_LOAD_LOCAL) { continue; }
            $ll = $this->asLoadLocal($a);
            if (isset($this->candidates[$ll->name])) { continue; }
            // CELL, not unknown: the callee is only known at run time, so the
            // slot has to be self-describing for the caller to read back what
            // was written — and it is a cell that the invoke's scratch-and-
            // rebox path keys on ({@see EmitLlvmCalls::emitDynByRefArg}).
            $this->candidates[$ll->name] = Type::cell();
        }
    }

    /**
     * Treat every bare local argument as possibly an out-parameter. Only for a
     * callee NOTHING in the program declares — the call is already an error, so
     * this trades a refusal we cannot justify for the failure php actually has.
     *
     * @param Node[] $args
     */
    private function vivifyBareLocals(array $args): void
    {
        foreach ($args as $a) {
            if ($a->kind !== Node::KIND_LOAD_LOCAL) { continue; }
            $ll = $this->asLoadLocal($a);
            if (isset($this->candidates[$ll->name])) { continue; }
            $this->candidates[$ll->name] = Type::cell();
        }
    }

    /**
     * The module function name implementing `$class::$method`, walking the
     * parent chain — methods live in the function list as `Class__method` and
     * an inherited one is only present under its DECLARING class. '' when no
     * ancestor declares it (an interface, a builtin, an erased receiver).
     */
    private function declaredInAncestry(string $class, string $method): bool
    {
        $cur = $class;
        $guard = 0;
        while ($cur !== '' && $guard < 64) {
            if (isset($this->refMasks[$cur . '__' . $method])) { return true; }
            $cur = $this->classParent[$cur] ?? '';
            $guard = $guard + 1;
        }
        return false;
    }

    private function resolveMethodFn(string $class, string $method): string
    {
        $cur = $class;
        $guard = 0;
        while ($cur !== '' && $guard < 64) {
            $cand = $cur . '__' . $method;
            if (isset($this->refMasks[$cand])) { return $cand; }
            $cur = $this->classParent[$cur] ?? '';
            $guard = $guard + 1;
        }
        // No ancestor declares it — an INTERFACE receiver, which is how a real
        // application spells a collaborator (`?MarshallerInterface $marshaller`
        // then `$this->marshaller->marshall($values, $failed)`). The
        // implementation lives on some class that implements it, and php
        // requires an override's by-ref-ness to match the declaration, so ANY
        // declarer answers the question. This mirrors the widening
        // {@see EmitLlvmObjects::emitMethodCall} already does when it scans
        // every class for a declarer.
        return $this->anyDeclarer[$method] ?? '';
    }

    // Typed reads — a base-typed `$n` resolves fields by OFFSET under
    // self-host and would pick the wrong slot.
    private function asCall(Node $n): \Compile\Mir\Call { return $n; }
    private function asStaticCall(Node $n): \Compile\Mir\StaticCall_ { return $n; }
    private function asNewObj(Node $n): \Compile\Mir\NewObj { return $n; }
    private function asMethodCall(Node $n): \Compile\Mir\MethodCall_ { return $n; }
    private function asStoreDynProp(Node $n): \Compile\Mir\StoreDynProp_ { return $n; }
    private function asInvoke(Node $n): \Compile\Mir\Invoke_ { return $n; }
    private function asLoadLocal(Node $n): \Compile\Mir\LoadLocal { return $n; }
    private function asPropAccess(Node $n): \Compile\Mir\PropertyAccess_ { return $n; }
    private function asArrayAccess(Node $n): \Compile\Mir\ArrayAccess_ { return $n; }
    private function asStoreLocal(Node $n): StoreLocal { return $n; }
    private function asClosure(Node $n): \Compile\Mir\Closure_ { return $n; }
    private function asStoreElement(Node $n): \Compile\Mir\StoreElement { return $n; }
    private function asForeach(Node $n): \Compile\Mir\Foreach_ { return $n; }
}
