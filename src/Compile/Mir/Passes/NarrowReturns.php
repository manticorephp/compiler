<?php

namespace Compile\Mir\Passes;

use Compile\Mir\FunctionDef;
use Compile\Mir\Module;
use Compile\Mir\Node;
use Compile\Mir\Pass;
use Compile\Mir\Return_;
use Compile\Mir\Type;
use Compile\Mir\Walk;

/**
 * Narrow an `array` / un-hinted function return from `unknown` to a
 * concrete `vec[T]` when every value-returning path yields a vec.
 *
 * The `array` type hint lowers to `unknown` ({@see LowerFromAst::
 * lowerTypeHint}), so a `function build(): array` that only does
 * positional append / array-literal returns is invisible to the rc
 * machinery — its call result is `unknown`, never tracked, and the
 * returned (+1 owned) vec leaks at every call site.
 *
 * This pass closes that gap by body analysis: if all of a function's
 * `return $v` statements carry a `vec` type (and at least one does),
 * its `returnType` is rewritten to that vec. {@see InsertMemoryOps}
 * then sees the call result as an owned vec and plans its release.
 * The LLVM ABI is uniform i64, so narrowing the return type never
 * changes the emitted signature — only the rc decisions.
 *
 * Runs to a fixpoint, re-running {@see InferTypes} after each sweep so
 * chained array-returning callers (`A` returns `B()` returns vec) pick
 * up the narrowed sigs. Conservative: a single non-vec value-return
 * (assoc / scalar / null) leaves the function `unknown` untouched, so
 * soundness of the rc discipline is preserved.
 */
final class NarrowReturns implements Pass
{
    public const NAME = 'narrow-returns';

    /**
     * Accumulator for {@see collectReturns}. Kept on `$this` rather than
     * a by-ref param — the self-host backend drops writes to `array &$p`
     * across nested recursive calls.
     * @var Return_[]
     */
    private array $collected = [];

    /** @var array<string, \Compile\Mir\ClassDef> */
    private array $classes = [];
    /** @var array<string, \Compile\Mir\EnumDef> */
    private array $enums = [];

    private ?Module $module = null;

    /**
     * @param bool $concreteOnly when true, narrow ONLY to a concretely-shaped
     *   array (definite element/key). Used for an EARLY pass before Monomorphize
     *   so a literal-returning `mk(){ return ["x"=>1]; }` gets a concrete sig
     *   (callers fuse / specialize on it) WITHOUT prematurely locking an erased
     *   helper return (`f(array $a){ return array_map(fn,$a); }` → vec[unknown])
     *   that Monomorphize must specialize first. The default (post-Mono) pass
     *   narrows every agreeing array return.
     */
    /**
     * A FULL inference ran during this pass, and only light rounds followed it:
     * each of those re-inferred the callers of what it narrowed. A caller about
     * to re-infer the module only to type it can skip that.
     */
    public bool $moduleTyped = false;

    /**
     * The incoming module has bodies no full inference has scanned (a light
     * Monomorphize round), so the pass runs one even if nothing narrows.
     */
    public bool $needsFullInfer = false;

    public function __construct(private bool $concreteOnly = false, private ?\Compile\Mir\AnalysisContext $analysis = null, private bool $targetedInfer = false) {}

    public function name(): string { return self::NAME; }

    /** @return string[] */
    public function requires(): array { return [InferTypes::NAME]; }

    public function run(Module $module): Module
    {
        $this->classes = $module->classes;
        $this->module = $module;
        $this->enums = $module->enums;
        // A GENERIC method's body is shared by every instantiation, so its
        // return type is deliberately erased (a cell carrying its tag). Narrowing
        // it to whatever one call site happened to store would type every OTHER
        // instantiation wrong — with a `Box<string>` and a `Box<float>` in the
        // same program, the float store narrowed `get()` to float and the string
        // came back as a double's bit pattern.
        $generic = [];
        foreach ($module->classes as $cd) {
            foreach ($cd->genericReturns as $m => $ignored) {
                $generic[$cd->name . '__' . $m] = true;
            }
        }
        // Bounded fixpoint: each productive sweep narrows >=1 function,
        // which is monotonic, so the function count caps the iterations.
        $iters = 0;
        $closing = false;
        $sawFull = false;
        // The instance of the last FULL inference, and whether a LIGHT round
        // ({@see InferTypes::reinferAfterNarrow}) ran since. A narrowing only
        // moves the callers of what it narrowed, so a round re-infers just those
        // until narrowing stops, and one full inference then closes the fixpoint
        // exactly as before — instead of a full inference per narrowed chain link.
        $light = null;
        $lastLight = false;
        // The early pass need not close on a full inference: the pipeline re-infers
        // right after it. The late one must. A module scan in a closing run can still
        // retype a property, and stopping early leaves it narrower than its stores.
        $closeOnFull = !$this->concreteOnly;
        $lastRunMoved = false;
        /** @var array<string, bool> $lastMovedNames */
        $lastMovedNames = [];
        // A light round that still moved something disagrees with the full run (it re-infers with stale tables): the
        // full run undoes it and reports that as a move, so the shortcut would never end. Tried once, then full runs.
        $shortcutOff = false;
        $max = \count($module->functions) + 2;
        /** @var array<string, bool> $narrowedNames */
        $narrowedNames = [];
        while ($iters < $max) {
            $iters = $iters + 1;
            $roundT = \Compile\Stats::begin('  narrow round ' . (string)$iters);
            $changed = false;
            $narrowed = 0;
            /** @var array<string, bool> $narrowedNames */
            $narrowedNames = [];
            foreach ($module->functions as $fn) {
                if (isset($generic[$fn->name])) { continue; }
                if ($this->narrowFunction($fn)) {
                    $changed = true;
                    $narrowed = $narrowed + 1;
                    $narrowedNames[$fn->name] = true;
                    // A function that narrows only AFTER a full inference is one the
                    // dependency model failed to invalidate — name it, that is the
                    // bug report the scope cannot produce for itself.
                    if ($this->analysis !== null) { $this->analysis->changes->addReturn($fn->name); }
                }
            }
            \Compile\Stats::step('  narrow round ' . (string)$iters
                . ' (narrowed ' . (string)$narrowed . ')', $roundT, -1, -1);
            \Compile\Stats::bump('narrow.rounds', 1);
            if (\Compile\Stats::reporting() && $narrowed > 0 && \getenv('MANTICORE_NARROW_MOVED') === '1') {
                \Compile\Stats::line('  narrowed: ' . \implode(' ', \array_slice(\array_keys($narrowedNames), 0, 12)));
            }
            if (\Compile\Stats::$on && $narrowed > 0 && $iters > 1 && !$lastLight) {
                // The round after a FULL inference narrowed something the light rounds never reached.
                \Compile\Stats::line('  narrow: after a full inference ' . (string)$narrowed . ' more: '
                    . \implode(' ', \array_slice(\array_keys($narrowedNames), 0, 12)));
            }
            if (!$changed) {
                // Converged — but if every inference since the last full one was
                // scoped, that convergence is only as good as the scope. Run one
                // full inference and let the loop have another go; a second
                // no-change round after a FULL inference is the real fixpoint.
                // A light round is scoped the same way, so it closes the same way.
                if ($lastLight && $this->analysis === null) {
                    if (!$closeOnFull) { break; }
                } elseif (!$lastLight) {
                    // Nothing narrowing is not yet a fixpoint: a scan in the last run
                    // can have changed facts after its walk. The last full run has to
                    // have moved nothing.
                    $mustInfer = $this->needsFullInfer && (!$this->moduleTyped || $lastRunMoved);
                    if ($mustInfer && $lastRunMoved && $this->moduleTyped && $light !== null && !$shortcutOff
                        && \getenv('MANTICORE_NARROW_NOSHORTCUT') !== '1') {
                        // The last full run moved facts after its walk read them. Its neighbours re-infer from the
                        // moved set alone; only a move there needs another full run to close the fixpoint.
                        $stage = '  narrow light moved round ' . (string)$iters;
                        $inferT = \Compile\Stats::begin($stage);
                        $left = $light->reinferAfterMoved($module, $lastMovedNames);
                        \Compile\Stats::step($stage . ' (moved ' . (string)$left . ')', $inferT, -1, -1);
                        if ($left === 0) { break; }
                        $shortcutOff = true;
                        $lastMovedNames = [];
                    }
                    if (!$mustInfer) {
                        if (!$this->targetedInfer || $this->analysis === null || $sawFull) { break; }
                        $closing = true;
                        $sawFull = true;
                    }
                }
            } else {
                $sawFull = false;
                if ($light !== null) {
                    $stage = '  narrow light round ' . (string)$iters;
                    $inferT = \Compile\Stats::begin($stage);
                    $light->reinferAfterNarrow($module, $narrowedNames);
                    $lastLight = true;
                    \Compile\Stats::step($stage, $inferT, -1, -1);
                    continue;
                }
            }
            $stage = '  narrow InferTypes round ' . (string)$iters;
            $inferT = \Compile\Stats::begin($stage);
            // Report the closure this round WOULD infer over, whether or not the
            // scope is actually applied. Nothing measured this before, which is
            // why nobody noticed the targeted mode never engaged: a single method
            // call anywhere in the module made every round conservative.
            if ($this->analysis !== null) {
                \Compile\Stats::line('  narrow scope: changed='
                    . (string)\count($this->analysis->changes->functions)
                    . ' would-target=' . (string)\count($this->analysis->invalidated())
                    . ' of ' . (string)\count($module->functions)
                    . ' | edges=' . (string)$this->analysis->dependencies->edgeCount()
                    . ' | escapers=' . (string)$this->analysis->barriers->escaperCount()
                    . ' fallback=' . ($this->analysis->isConservativeFallback() ? 'yes' : 'no'));
            }
            // Targeted rounds are cheap but they close the fixpoint EARLY: a
            // function outside the scope keeps last round's node types, so the
            // next narrow round has nothing new to narrow it with and the loop
            // exits believing it converged. Measured: 210 more boxed values than
            // the full-inference build. So the round AFTER an apparent
            // convergence is run FULL — see the closing pass below — and this
            // one stays targeted.
            $scope = ($this->targetedInfer && $this->analysis !== null && !$closing)
                ? $this->analysis->scope() : null;
            $closing = false;
            // The scope for THIS round has been read; from here the set is the
            // next round's worklist, so it starts empty and collects what this
            // inference moves.
            if ($this->analysis !== null) { $this->analysis->beginRound(); }
            $infer = new InferTypes($scope, $this->analysis);
            $infer->closePropHops = !$this->concreteOnly;
            $typesBefore = $this->needsFullInfer ? $infer->fingerprintAll($module) : [];
            $probeMoved = $this->needsFullInfer && \getenv('MANTICORE_NARROW_MOVED') === '1';
            /** @var array<string, string[]> $probeDumps */
            $probeDumps = [];
            if ($probeMoved) {
                foreach ($module->functions as $pf) { $probeDumps[$pf->name] = $infer->typeDump($pf); }
            }
            $infer->run($module);
            $lastMovedNames = [];
            if ($this->needsFullInfer) {
                foreach ($infer->fingerprintAll($module) as $mn => $mfp) {
                    if (($typesBefore[$mn] ?? 0) !== $mfp) { $lastMovedNames[$mn] = true; }
                }
            }
            $lastRunMoved = $lastMovedNames !== [];
            if ($probeMoved) {
                $typesAfter = $infer->fingerprintAll($module);
                $pm = 0;
                foreach ($typesAfter as $pn => $pfp) {
                    if (($typesBefore[$pn] ?? 0) === $pfp) { continue; }
                    $pm = $pm + 1;
                    if ($pm > 6) { continue; }
                    foreach ($module->functions as $pf2) {
                        if ($pf2->name !== $pn) { continue; }
                        $now = $infer->typeDump($pf2);
                        $was = $probeDumps[$pn] ?? [];
                        $di = 0;
                        while ($di < \count($now) && $di < \count($was) && $now[$di] === $was[$di]) { $di = $di + 1; }
                        \Compile\Stats::line('  moved: ' . $pn . ' @' . (string)$di . ' `' . ($was[$di] ?? '-') . '` -> `' . ($now[$di] ?? '-') . '`');
                        break;
                    }
                }
                \Compile\Stats::line('  moved: round ' . (string)$iters . ' ' . (string)$pm . ' function(s)');
            }
            $this->moduleTyped = $scope === null;
            $lastLight = false;
            $light = ($scope === null && $this->analysis === null) ? $infer : null;
            // THE HARNESS. `MANTICORE_INFER_DIFF=1` asks the one question three
            // rounds of theory could not answer: after the SCOPED pass, does a
            // FULL pass still move anything? Every name it prints is a function
            // the scope failed to bring up to date — the bisect list. The full
            // pass also leaves the module correctly typed, so the mode is safe to
            // run on any build; it only costs a second inference per round.
            if ($scope !== null && \getenv('MANTICORE_INFER_DIFF') === '1') {
                $inScope = [];
                foreach ($scope->functions as $sn) { $inScope[$sn] = true; }
                \Compile\Stats::line("  infer-diff: scope holds " . (string)\count($inScope) . " fn(s)");
                $before = $infer->fingerprintAll($module);
                /** @var array<string, string[]> $dumps */
                $dumps = [];
                foreach ($module->functions as $df) { $dumps[$df->name] = $infer->typeDump($df); }
                $retBefore = [];
                foreach ($module->functions as $bf) {
                    $rt = $bf->returnType;
                    $retBefore[$bf->name] = $rt->kind . '/'
                        . ($rt->element === null ? '-' : $rt->element->kind);
                }
                $check = new InferTypes(null, null);
                $check->run($module);
                $after = $check->fingerprintAll($module);
                $moved = 0;
                foreach ($after as $name => $fp) {
                    if (($before[$name] ?? 0) === $fp) { continue; }
                    $moved = $moved + 1;
                    if ($moved <= 12) {
                        $rt2 = '?';
                        foreach ($module->functions as $af) {
                            if ($af->name !== $name) { continue; }
                            $rt2 = $af->returnType->kind . '/'
                                . ($af->returnType->element === null ? '-' : $af->returnType->element->kind);
                            break;
                        }
                        $rt1 = $retBefore[$name] ?? '?';
                        \Compile\Stats::line('  infer-diff: SCOPE MISSED ' . $name
                            . '  ret ' . $rt1 . ' -> ' . $rt2
                            . ($rt1 === $rt2 ? '  (BODY only)' : '')
                            . '  in-scope=' . (isset($inScope[$name]) ? 'y' : 'n'));
                        foreach ($module->functions as $af2) {
                            if ($af2->name !== $name) { continue; }
                            $now = $check->typeDump($af2);
                            $was = $dumps[$name] ?? [];
                            $di = 0;
                            while ($di < \count($now) && $di < \count($was) && $now[$di] === $was[$di]) { $di = $di + 1; }
                            \Compile\Stats::line('  infer-diff:   first diff @' . (string)$di . ': scoped `'
                                . ($was[$di] ?? '-') . '` full `' . ($now[$di] ?? '-') . '`');
                            break;
                        }
                    }
                }
                \Compile\Stats::line('  infer-diff: round ' . (string)$iters . ' — '
                    . (string)$moved . ' function(s) a FULL pass still moved');
            }
            \Compile\Stats::step($stage,
                $inferT, \count($module->functions), -1);
        }
        if ($iters >= $max) {
            // Every productive sweep narrows monotonically, so the function count
            // bounds the rounds: reaching it means two owners re-type a return
            // against each other, and the module is NOT at a fixpoint. That once
            // cost symfony-app 18 minutes in silence (a fused array_map keyed one
            // way by inference and another by this pass); fail loudly instead.
            throw new \RuntimeException('NarrowReturns: no fixpoint after ' . (string)$max
                . ' rounds; still re-typed: ' . \implode(' ', \array_slice(\array_keys($narrowedNames), 0, 12)));
        }
        if (!$this->concreteOnly) { InferTypes::dropSettledBoxBacks($module); }
        $module->markPassApplied(self::NAME);
        return $module;
    }

    /**
     * Narrow `$fns` against their bodies as typed now, without a fixpoint of
     * its own: {@see Monomorphize} hands a clone's return to its callers
     * between rounds. Returns the names that narrowed.
     * @param FunctionDef[] $fns
     * @return array<string, bool>
     */
    public function narrowSome(Module $module, array $fns): array
    {
        $this->classes = $module->classes;
        $this->module = $module;
        $this->enums = $module->enums;
        /** @var array<string, bool> $out */
        $out = [];
        foreach ($fns as $fn) {
            if ($this->narrowFunction($fn)) {
                $out[$fn->name] = true;
                if ($this->analysis !== null) { $this->analysis->changes->addReturn($fn->name); }
            }
        }
        return $out;
    }

    /** Returns true if the function's return type was narrowed. */
    private function narrowFunction(FunctionDef $fn): bool
    {
        // A reflection invoke trampoline (__mc_rtramp_*) has NO direct MIR caller
        // — it is reached only through the indirect `__mc_refl_invoke` builtin,
        // whose ABI fixes the return as a boxed cell. Narrowing its `mixed`
        // return to a concrete scalar would drop the box, so the indirect caller
        // reads a raw int as a cell (`invoke(sum())` → 3.45e-323 not 7). Its
        // return type is a hard contract, not an inferred convenience.
        if (\Compile\Mir\Passes\TrampolineSynth::isSynthReturn($fn->name)) { return false; }
        // An IMPORTED signature is a contract with an already-compiled body: the
        // library narrowed (or did not) when IT was built, and the value it
        // returns has that representation. Re-deciding here from this module's
        // call sites would change what the caller unpacks, not what the callee
        // packs. It is only safe today by accident — an extern has no return
        // statements, so the scan below finds nothing — and that accident would
        // stop protecting anything the moment the pass grew a signature-level
        // rule.
        // (an adapter a native library calls returns what the library was compiled for)
        if ($fn->isExtern || \Compile\Native\NativeLib::declared($fn->name)) { return false; }
        // A `?array` return the native backend made a cell (its `[]` is the null buffer: only a cell keeps null apart,
        // LowerClosures::eraseUnknownParams) stays one.
        if ($fn->returnNullHinted && $fn->returnArrayHinted && $fn->returnType->kind === Type::KIND_CELL
            && \Manticore\CompileArgs::$backend === 'native') { return false; }
        // Only un-resolved returns (bare `array` / no hint) are candidates —
        // EXCEPT the full pass may WIDEN an already-narrowed concrete scalar-element
        // array to a CELL element. The early (concreteOnly) pass can lock a
        // `vec[string]` from a pre-convergence view of a `null|string` accumulator
        // (`$r[] = $c ? null : $s`) that later settles to `vec[cell]`; a caller then
        // reads the box_null cells as raw string pointers → var_dump SIGSEGV. This
        // widen is monotone (cell is the top element, so it never re-fires) and only
        // ever moves scalar → cell, never the reverse.
        $rt = $fn->returnType;
        // A SHAPE return: its fields are the contract every caller reads by, so
        // they are never re-derived from the body — but a container field's
        // ELEMENT claim holds only as far as each return proves it. `return
        // [$by, 0]` with an erased `$by` under `array{0: array<string, int[]>}`
        // handed callers a list of tagged words typed `int[]`.
        if ($rt->isShape()) {
            if ($this->concreteOnly) { return false; }
            $this->collected = [];
            $this->collectReturns($fn->body);
            $proved = $rt;
            foreach ($this->nonNullReturns($this->collected) as $ret) {
                $p = $proved->proveShapeFields(TypeCheck::givenShape($ret->value));
                if ($p !== null) { $proved = $p; }
            }
            if ($proved === $rt) { return false; }
            $fn->returnType = $proved;
            return true;
        }
        $mayWiden =!$this->concreteOnly && $rt->isArray() && $rt->element !== null
            && $rt->element->kind !== Type::KIND_CELL;
        if ($rt->kind !== Type::KIND_UNKNOWN && !$mayWiden) { return false; }
        // Early (concreteOnly) pass: a function with an ERASED param (bare
        // `array` / unknown) has a return that Monomorphize can still re-shape
        // per call site (`flip(array $a){ $o[$v]=… }` becomes assoc once $a is
        // vec[string]). Narrowing it now from the erased view (vec[int]) would
        // lock the wrong type. Defer such functions to the post-Mono pass; only
        // param-independent returns (a literal-returning `mk()`) narrow early.
        if ($this->concreteOnly && $this->hasErasedParam($fn)) { return false; }
        $this->collected = [];
        $this->collectReturns($fn->body);
        $returns = $this->collected;
        if (\count($returns) === 0) { return false; }
        // All value-returns must agree on a single container kind (vec or
        // assoc). A bare `array` hint lowers to `unknown`, so without this
        // the caller types the result `unknown` and reads `$r["k"]` as a
        // vec index (the key pointer as an i64 offset) → wild read.
        // A `?array` fn returns null on some path. Skip the null arms when
        // picking the shape and when joining: a null rides an array slot raw as
        // ptr 0 (an allocated `[]` is a real pointer, so they never collide), so
        // the array type is still the honest one. Without this a single
        // `return null;` left the whole fn `unknown` and the caller rendered the
        // returned array's pointer as `int(<ptr>)`.
        $returns = $this->nonNullReturns($returns);
        if (\count($returns) === 0) { return false; }
        // A return of the function's own call (`return $this->sortMiddleware(…)`) answers whatever the other returns
        // do: it proves nothing, and its `unknown` vetoed them (Laravel's SortedMiddleware::sortMiddleware stayed
        // unknown, which the native backend cannot lower).
        $own = [];
        foreach ($returns as $ret) {
            if (!$this->isSelfCall($fn, $ret->value)) { $own[] = $ret; }
        }
        if ($own !== []) { $returns = $own; }
        $first = $returns[0]->value->type;
        // An OBJECT return. This pass was built for bare-`array` erasure, so it
        // only ever narrowed arrays — a function returning an object, or a union
        // of them, kept its `unknown` return and the caller could resolve NOTHING
        // on the result: `pick(true)->speak()` rendered its string as a raw
        // pointer. Join the returns into the one class they all are, or the union
        // of the classes they can be, so a method call dispatches on class_id.
        //
        // Only in the FULL pass: the early one exists to leave shapes that
        // Monomorphize will still change, and an object return is not one.
        // A declared `: array` returning an object is php's TypeError at the return, never an object contract (#842).
        if (!$this->concreteOnly && $this->isObjectish($first) && !$fn->returnArrayHinted) {
            return $this->narrowObjectReturn($fn, $returns);
        }
        if (!$first->isArray()) { return false; }
        // An empty / unrefined array literal (`[]` → vec[unknown]) is
        // shape-agnostic: php's `[]` is compatible with a vec AND an assoc
        // sibling. Take the vec-vs-assoc shape from the first CONCRETE-element
        // return and let an unrefined arm defer to it, instead of the first
        // return fixing the shape (so `if (!$xs) return []; return ["k"=>…];`
        // narrows to the assoc rather than conflicting to `unknown`).
        $shapeRef = $first;
        foreach ($returns as $ret) {
            $t = $ret->value->type;
            if ($t->isArray() && $t->element !== null
                && $t->element->kind !== Type::KIND_UNKNOWN) {
                $shapeRef = $t;
                break;
            }
        }
        // KEYED-ness, not isAssoc(): `isAssoc()` is string-key-only, so a
        // CELL-keyed array (the `$o[$k] = …` an erased foreach key builds)
        // answers isVec() and its key was rebuilt away here — the returned array
        // still held string keys at runtime, and the caller's foreach then read
        // each one as a raw int (`4364574184=10`). Carry whatever key the shape
        // reference has.
        $isKeyed = $shapeRef->key !== null;
        $elem = null;
        $key = null;
        foreach ($returns as $ret) {
            $t = $ret->value->type;
            if (!$t->isArray()) { return false; }
            $unrefined = $t->element === null || $t->element->kind === Type::KIND_UNKNOWN;
            // A concrete array must agree on the shape; an unrefined `[]` defers
            // (contributes no element/key info).
            if (!$unrefined && ($t->key !== null) !== $isKeyed) { return false; }
            // An erased element still knows its KEY channel: a bare `array` property the class fills by string
            // key, returned under `@return string[][]`, is a hashed buffer the claim's int keys would misread.
            if ($unrefined) {
                if ($isKeyed && $t->key !== null) { $key = $key === null ? $t->key : Type::joinKey($key, $t->key); }
                continue;
            }
            $elem = $elem === null ? $t->element : $this->joinElem($elem, $t->element);
            if ($isKeyed) {
                $k = $t->key ?? Type::unknown();
                $key = $key === null ? $k : Type::joinKey($key, $k);
            }
        }
        if ($elem === null) {
            // only empty / unrefined literals (`return [];`): the body proves no shape, a declared array
            // (`@return array<string, int>`) stands — rebuilt from `[]` it fell to `vec[unknown]`
            // — unless the erased arms proved the KEY channel the declared one contradicts: the element claim
            // stands, the key follows the body.
            // An erased VALUE (not a `[]` literal) whose keys are unknown is no proof of packed keys either: the
            // `T[]` claim says nothing about them, so the key goes to the tagged channel.
            if ($rt->isArray() && $key === null && $this->keyKindOf($rt) === '' && $rt->element !== null
                && $rt->element->kind !== Type::KIND_UNKNOWN) {
                foreach ($returns as $ret) {
                    if ($ret->value->kind !== Node::KIND_ARRAY_LIT) { $key = Type::cell(); $isKeyed = true; break; }
                }
            }
            if ($rt->isArray()) {
                if (!$mayWiden || $key === null || $key->kind === Type::KIND_UNKNOWN || $rt->element === null
                    || $this->keyKindOf($rt) === $key->kind) { return false; }
                $elem = $rt->element;
            } else {
                $elem = Type::unknown();
            }
        }
        $result = $isKeyed
            ? Type::assoc($key ?? Type::unknown(), $elem)
            : Type::vec($elem);
        // Early (pre-Monomorphize) pass: only adopt a fully concrete shape, so an
        // erased helper return (vec[unknown] from array_map over a bare-array
        // param) is left for Monomorphize to specialize then the post-Mono pass.
        if ($this->concreteOnly && !$this->isConcreteArray($result)) { return false; }
        // Widening an already-narrowed return: accept a CELL-element result (the
        // scalar → cell correction) or a KEYED-ness correction, and only when it
        // actually differs — never re-narrow a concrete scalar to a different
        // scalar (would not converge).
        //
        // The keyed-ness arm exists because `@return string[]` lowers to a VEC —
        // php's docblock says what the VALUES are and nothing about the keys — so
        // `/** @return string[] */ function f(int $i): array { return ["k" . $i =>
        // "v" . $i]; }` declared int keys over a hashed buffer, and the caller's
        // foreach read each string key with the raw `__mir_array_key_at`:
        // `4364574184=v1`. The body BUILDS the buffer, so the body is the truth;
        // the annotation only ever narrows the element. Monotone in the same
        // sense as the cell widen — the shapes then agree and the guard below
        // stops the next sweep. Same symptom the cell-KEY comment above records,
        // one gate further on.
        if ($mayWiden) {
            // KEYED-ness and the key KIND, never isAssoc(): that answers true
            // only for a STRING key, so a CELL-keyed result (a vec arm joined
            // with an assoc one) read as "not assoc" and the declared vec's int
            // keys stood — the same distinction the shape reference above draws.
            $keyFix = $this->keyKindOf($rt) !== $this->keyKindOf($result);
            // An `unknown` element is the ABSENCE of an answer, not one: a sweep
            // narrows every function against the bodies the LAST inference left,
            // so a callee narrowed in the same sweep still reads unknown to its
            // callers here. `fixed_tables(): array { static $cache …; $cache =
            // [construct(…), construct(…)]; return $cache; }` locked
            // `vec[unknown]` that way and never took the `vec[vec[vec[int]]]` its
            // body settles to, so `$lh = $t[0]` merged a cell against
            // `vec[vec[int]]` and inflate boxed its Huffman tables per call.
            // Monotone: unknown -> concrete, after which only the cell widen moves.
            $refine = $rt->element !== null && $rt->element->kind === Type::KIND_UNKNOWN
                && $result->element !== null && $result->element->kind !== Type::KIND_UNKNOWN;
            // The same absence one level down: a sweep that ran before a local
            // settled locked `assoc[string, assoc[string, unknown]]` for a body
            // that returns `assoc[string, assoc[string, assoc[string, cell]]]`.
            // The caller then walked the real nested arrays under the stale
            // shorter type (empty rows, SIGSEGV, double free). Monotone: once
            // the claim holds no unknown the refinement stops firing.
            if (!$refine && $rt->element !== null && $result->element !== null
                && $this->hasUnknownDeep($rt->element) && !$this->hasUnknownDeep($result->element)) {
                $refine = true;
            }
            if (!$keyFix && !$refine
                && ($result->element === null || $result->element->kind !== Type::KIND_CELL)) {
                // The cell correction below the top level: `@return array<string, string[]>` over a body whose lists
                // hold cells (`array_merge($out[$k] ?? [], [$s])`) had callers read the tagged words as strings.
                $deep = $rt->element === null || $result->element === null ? null
                    : $this->widenNested($rt->element, $result->element);
                if ($deep === null) { return false; }
                $fn->returnType = $rt->withElement($deep);
                return true;
            }
            if (!$keyFix && !$refine
                && $rt->element !== null && $rt->element->kind === $result->element->kind) {
                return false;
            }
            // A key-channel fix moves the KEY, not the element: a declared SHAPE
            // element is the contract callers read its fields by. Rebuilt from the
            // body it fell to `vec[cell]`, so `$p[0]` of `array<int, array{0: int,
            // …}>` typed int before this pass and cell after it, and an int list
            // fed from it no longer matched the `int[]` callee Monomorphize had
            // already bound.
            $re = $result->element;
            if ($keyFix && $rt->element !== null && $rt->element->isShape()
                && $re !== null && $re->kind === Type::KIND_ARRAY) {
                $result = $result->withElement($rt->element->proveShapeFields($re) ?? $rt->element);
            }
        }
        $declared = $this->module === null ? null : ($this->module->declaredReturnTypes[$fn->name] ?? null);
        if ($declared !== null && $declared->isAssoc() && $rt->isAssoc() && !$fn->isPrelude
            && ($result->key === null || $result->key->kind === Type::KIND_INT)) {
            $this->module->docMismatch($fn, $returns[0]->line, '@return', $declared, $result);
        }
        $fn->returnType = $result;
        return true;
    }

    /** The key CHANNEL of an array type: its key kind, or '' for a vec (int
     *  keys, carried as an absent key). */
    private function keyKindOf(Type $t): string
    {
        return $t->key === null ? '' : $t->key->kind;
    }

    /**
     * Narrow a function whose every return is an object to that class, or to the
     * union of the classes it can be.
     *
     * @param \Compile\Mir\Return_[] $returns
     */
    private function narrowObjectReturn(FunctionDef $fn, array $returns): bool
    {
        $names = [];
        $atoms = [];
        foreach ($returns as $ret) {
            $t = $ret->value->type;
            if (!$this->isObjectish($t)) { return false; }
            foreach ($this->atomsOf($t) as $a) {
                $cls = $a->class ?? '';
                if (!$this->isPlainClass($cls)) { return false; }
                if (isset($names[$cls])) { continue; }
                $names[$cls] = true;
                $atoms[] = $a;
            }
        }
        if ($atoms === []) { return false; }
        $result = \count($atoms) === 1 ? $atoms[0] : Type::union($atoms);
        if ($result->kind === $fn->returnType->kind
            && ($result->class ?? '') === ($fn->returnType->class ?? '')) {
            return false;
        }
        $fn->returnType = $result;
        return true;
    }

    /**
     * Join two element types for a return join. `Type::unionWith` answers
     * `unknown` for ANY kind mismatch, which is a LIE about a heterogeneous
     * element: `vec[cell]` (a `[false,'loc']` literal, already repaired by
     * {@see InferNodes::inferArrayLit}) joined with `vec[string]` came back
     * `vec[unknown]`, and the reader then rendered a boxed `false` as a raw
     * pointer. A value pair that disagrees is a CELL — it carries its own tag.
     *
     * Mirrors {@see InferTypes::unifyToCell}/`isValueKind`, which this pass
     * cannot reach (it is a Pass class, not the InferTypes trait host); the
     * same duplication `InferTypes::arrayElemMerge` already lives with.
     */
    private function joinElem(Type $a, Type $b): Type
    {
        // UNKNOWN is the "not inferred yet" bottom, not "anything" — defer to the
        // concrete sibling (mirrors Type::joinElement). Without this a function
        // with `return [];` (vec[unknown]) beside `return explode(…)`
        // (vec[string]) narrowed to vec[unknown] and the caller read each string
        // element's pointer as a raw i64 (var_dump printed float garbage). The
        // very common `if (!$xs) return []; return <built array>;` shape.
        if ($a->kind === Type::KIND_UNKNOWN) { return $b; }
        if ($b->kind === Type::KIND_UNKNOWN) { return $a; }
        $j = $a->unionWith($b);
        if ($j->kind !== Type::KIND_UNKNOWN) { return $j; }
        if ($a->kind === Type::KIND_CELL || $b->kind === Type::KIND_CELL
            || ($this->isValueKind($a) && $this->isValueKind($b))) {
            return Type::cell();
        }
        return $j;
    }

    /** A concrete value-carrying kind, boxable into a cell. Mirror of
     *  {@see InferTypes::isValueKind}. */
    private function isValueKind(Type $t): bool
    {
        $k = $t->kind;
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT
            || $k === Type::KIND_STRING || $k === Type::KIND_BOOL
            || $k === Type::KIND_ARRAY || $k === Type::KIND_OBJ;
    }

    /**
     * The value-returns that are not a bare `null` ({@see narrowFunction}).
     * Kept on `$this`-free plain locals — a `Return_[]` in, a `Return_[]` out.
     *
     * @param \Compile\Mir\Return_[] $returns
     * @return \Compile\Mir\Return_[]
     */
    private function nonNullReturns(array $returns): array
    {
        $out = [];
        foreach ($returns as $ret) {
            if ($ret->value->type->kind === Type::KIND_NULL) { continue; }
            $out[] = $ret;
        }
        return $out;
    }

    /** `$v` is an untyped call of `$fn` itself: `f(…)`, `$this->m(…)`, `self::m(…)` / `static::m(…)`. */
    private function isSelfCall(FunctionDef $fn, Node $v): bool
    {
        if ($v->type->kind !== Type::KIND_UNKNOWN) { return false; }
        if ($v instanceof \Compile\Mir\Call) { return $v->function === $fn->name; }
        $m = '';
        if ($v instanceof \Compile\Mir\MethodCall_ && $v->object instanceof \Compile\Mir\LoadLocal && $v->object->name === 'this') { $m = $v->method; }
        if ($v instanceof \Compile\Mir\StaticCall_) { $m = $v->method; }
        return $m !== '' && \strlen($fn->name) > \strlen($m) + 2 && \strcasecmp(\substr($fn->name, -\strlen($m) - 2), '__' . $m) === 0;
    }

    /** An object, or a static union of object classes. */
    private function isObjectish(Type $t): bool
    {
        return $t->kind === Type::KIND_OBJ || $t->kind === Type::KIND_UNION;
    }

    /**
     * A plain user class — one whose value really is just a pointer to an object
     * of that layout.
     *
     * A Generator carries its yielded element/key IN the type, so narrowing to a
     * bare `obj<Generator>` would DROP them. A closure has no rc header and must
     * never be rc-managed as an object. An enum case is an ordinal, not a pointer.
     * None of the three may be joined into an object union.
     */
    private function isPlainClass(string $cls): bool
    {
        if ($cls === '' || $cls === 'Generator' || $cls === 'Closure') { return false; }
        if (\str_starts_with($cls, '__closure_')) { return false; }
        if (isset($this->enums[$cls])) { return false; }
        return isset($this->classes[$cls]);
    }

    /**
     * The object arms a type can be.
     *
     * @return Type[]
     */
    private function atomsOf(Type $t): array
    {
        if ($t->kind === Type::KIND_UNION) { return $t->atoms; }
        return [$t];
    }

    /** Any param is an erased array (bare `array` → unknown, or vec[unknown]) —
     *  its concrete shape, and thus the return, is only known after Monomorphize. */
    private function hasErasedParam(FunctionDef $fn): bool
    {
        foreach ($fn->params as $p) {
            $t = $p->type;
            if ($t->kind === Type::KIND_UNKNOWN) { return true; }
            if ($t->isVec()) {
                $e = $t->element;
                if ($e === null || $e->kind === Type::KIND_UNKNOWN) { return true; }
            }
        }
        return false;
    }

    /** An array whose element (and key, if assoc) is a definite type. */
    private function isConcreteArray(Type $t): bool
    {
        if (!$t->isArray()) { return false; }
        $e = $t->element;
        if ($e === null || !$this->isConcreteElem($e)) { return false; }
        if ($t->isAssoc()) {
            $key = $t->key;
            if ($key === null || !$this->isConcreteElem($key)) { return false; }
        }
        return true;
    }

    /**
     * The claimed container `$claim` with its element widened to a cell at the level where the body's `$got` holds
     * cells, or null when no level contradicts it. Monotone: a widened level is a cell and never moves again.
     */
    private function widenNested(Type $claim, Type $got): ?Type
    {
        if (!$claim->isArray() || !$got->isArray() || $claim->isShape()) { return null; }
        $ce = $claim->element;
        $ge = $got->element;
        if ($ce === null || $ge === null || $ce->kind === Type::KIND_CELL) { return null; }
        if ($ge->kind === Type::KIND_CELL) { return $claim->withElement($ge); }
        $deep = $this->widenNested($ce, $ge);
        return $deep === null ? null : $claim->withElement($deep);
    }

    /** An UNKNOWN anywhere in the element / key chain of an array type. */
    private function hasUnknownDeep(Type $t): bool
    {
        if ($t->kind === Type::KIND_UNKNOWN) { return true; }
        if (!$t->isArray()) { return false; }
        if ($t->element !== null && $this->hasUnknownDeep($t->element)) { return true; }
        return $t->key !== null && $this->hasUnknownDeep($t->key);
    }

    private function isConcreteElem(Type $t): bool
    {
        $k = $t->kind;
        if ($k === Type::KIND_UNKNOWN || $k === Type::KIND_CELL || $k === Type::KIND_VOID) {
            return false;
        }
        if ($k === Type::KIND_ARRAY) { return $this->isConcreteArray($t); }
        return true;
    }

    /**
     * Collect value-bearing `return` nodes from the function body into
     * `$this->collected`. Walk never descends into closure bodies (a
     * `closure` node exposes only its captures), so nested-closure
     * returns stay with their own FunctionDef.
     */
    private function collectReturns(Node $n): void
    {
        if ($n->kind === Node::KIND_RETURN) {
            if ($n->value !== null) { $this->collected[] = $n; }
            return;
        }
        foreach (Walk::children($n) as $c) { $this->collectReturns($c); }
    }
}
