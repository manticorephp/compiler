<?php

namespace Compile\Mir\Passes;

use Compile\Mir\AllocationKind;
use Compile\Mir\FunctionDef;
use Compile\Mir\Module;
use Compile\Mir\RefCell_;
use Compile\Mir\Node;
use Compile\Mir\Pass;
use Compile\Mir\Walk;

/**
 * Allocation-kind inference (contract step #4). Intraprocedural escape
 * analysis that stamps every allocating node (effects->alloc) with an
 * {@see AllocationKind}: RcHeap when its value can escape the frame,
 * NoRefcount when it is provably frame-confined.
 *
 * The verdict is what the future MemoryOps lowering (#5) consumes to
 * decide retain/release vs scope-exit free — keeping that decision out
 * of EmitLlvm's feature handlers.
 *
 * Method — top-down context threading. `escCtx` = "a value produced at
 * this position would escape the function frame". A node escapes when
 * its position is an escape sink:
 *  - return / throw value
 *  - any heap-store value (property / element / static-prop / dyn-prop)
 *  - any call / new / method / static / invoke argument (and method
 *    receiver, conservatively — the callee may retain `$this`)
 *  - an array-literal element value (flows into the container)
 *  - a closure capture / spread / ref-alias source
 *  - assignment into a local that itself escapes
 * Transparent nodes (ternary, match, `??`) forward the parent context
 * to their value branches.
 *
 * Escaping locals are found by a monotonic fixpoint: a `$x` read in an
 * escaping position escapes; `$a = $b` propagates escape from `$a` to
 * `$b`. By-ref params, static-locals, ref bindings and by-ref foreach
 * vars are seeded as escaping (their writes outlive the frame).
 *
 * Soundness: defaults to RcHeap; only the proven-confined case is
 * downgraded. Over-marking RcHeap is safe, under-marking is a UAF.
 */
final class InferAllocKind implements Pass
{
    /** Narrow to the concrete class so a field read uses ITS offsets. */
    private static function asRefCell(Node $n): RefCell_ { return $n; }

    public const NAME = 'infer-alloc-kind';

    public function name(): string { return self::NAME; }

    /** @return string[] */
    public function requires(): array { return [InferEffects::NAME]; }

    /** @var array<string, bool> locals whose value may escape the frame */
    private array $escaping = [];

    /**
     * @var array<string, bool> local name → whether it is a scalar int-keyed
     * vec (per its converged loads). Lets a `$a = []` empty literal — whose own
     * node type carries no element — inherit the local's refined type for the
     * arena decision. false is sticky (a proven-heap load disqualifies it).
     */
    private array $localArrayEligible = [];

    public function run(Module $module): Module
    {
        foreach ($module->functions as $fn) {
            // No body here to place allocations in: the library already decided.
            if ($fn->isExtern) { continue; }
            $this->analyzeFunction($fn);
        }
        $module->markPassApplied(self::NAME);
        return $module;
    }

    private function analyzeFunction(FunctionDef $fn): void
    {
        $this->escaping = [];
        // Seed names whose stores outlive the frame regardless of reads.
        foreach ($fn->params as $p) {
            if ($p->byRef) { $this->escaping[$p->name] = true; }
        }
        $this->seedBindings($fn->body);

        // Fixpoint: re-collect escaping locals until the set is stable.
        // Monotonic (only ever adds), so it terminates; bound defensively
        // by the number of distinct locals + 1.
        $guard = 0;
        while (true) {
            $before = \count($this->escaping);
            $this->traverse($fn->body, false, true);
            $after = \count($this->escaping);
            $guard = $guard + 1;
            if ($after === $before) { break; }
            if ($guard > 100) { break; }
        }

        // Refined per-local array types (for the empty-literal arena upgrade).
        $this->localArrayEligible = [];
        $this->collectLocalTypes($fn->body);

        // Assign verdicts with the settled escaping set.
        $this->traverse($fn->body, false, false);
    }

    /**
     * Record, per local, whether it is a scalar int-keyed vec (from its
     * converged array-typed LOADS). A `$a = []` literal has an empty node type,
     * so the store upgrade uses this instead. isset (not `?? null`): a missing
     * assoc key reads back as false under the self-hosted runtime. false is
     * sticky — a concretely-heap load (string/cell key, string/array/obj/cell
     * value) disqualifies; an unknown-element load is neutral (skipped).
     */
    private function collectLocalTypes(Node $n): void
    {
        if ($n->kind === Node::KIND_LOAD_LOCAL) {
            $t = $n->type;
            if ($t !== null && $t->isArray()) {
                $name = $n->name;
                $latchedFalse = isset($this->localArrayEligible[$name])
                    && $this->localArrayEligible[$name] === false;
                if (!$latchedFalse) {
                    if ($this->isArenaEligibleType($t)) {
                        $this->localArrayEligible[$name] = true;
                    } elseif ($this->isDefinitelyHeapArray($t)) {
                        $this->localArrayEligible[$name] = false;
                    }
                }
            }
        }
        foreach (Walk::children($n) as $c) { $this->collectLocalTypes($c); }
    }

    /**
     * Pre-mark names bound in ways that always escape: static-local
     * cells, ref aliases / binds, by-ref foreach vars.
     */
    private function seedBindings(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_STATIC_LOCAL_DECL) {
            $this->escaping[$n->name] = true;
        } elseif ($k === Node::KIND_REF_ALIAS) {
            $ra = $n;
            $this->escaping[$ra->target] = true;
            $this->escaping[$ra->source] = true;
        } elseif ($k === Node::KIND_REF_BIND) {
            $this->escaping[$n->target] = true;
        } elseif ($k === Node::KIND_REF_CELL) {
            // A reference cell can be STORED, so the storage it points at
            // outlives this frame's view of it by construction. An arena or
            // stack allocation would be freed at frame leave with the reference
            // still live — the one thing a reference must never allow.
            // ⚠ TYPED receiver — `lvalue` sits at a different offset here than
            // on RefAddr_, so a Node-typed read faults.
            $rc = self::asRefCell($n);
            $rlv = $rc->refSource;
            if ($rlv->kind === Node::KIND_LOAD_LOCAL) {
                $this->escaping[$rlv->name] = true;
            }
        } elseif ($k === Node::KIND_REF_ADDR) {
            // The target holds a raw interior address into the aliased
            // container; both the alias and (for `&$obj->prop`) the base object
            // must not be arena-allocated / freed while the alias is live.
            $ra = $n;
            $this->escaping[$ra->target] = true;
            if ($ra->lvalue->kind === Node::KIND_PROPERTY_ACCESS) {
                $base = $ra->lvalue->object;
                if ($base->kind === Node::KIND_LOAD_LOCAL) {
                    $this->escaping[$base->name] = true;
                }
            } elseif ($ra->lvalue->kind === Node::KIND_ARRAY_ACCESS) {
                $base = $ra->lvalue->array;
                if ($base->kind === Node::KIND_LOAD_LOCAL) {
                    $this->escaping[$base->name] = true;
                }
            }
        } elseif ($k === Node::KIND_FOREACH) {
            $fe = $n;
            if ($fe->byRef) { $this->escaping[$fe->valueVar] = true; }
        }
        foreach (Walk::children($n) as $c) { $this->seedBindings($c); }
    }

    /**
     * Walk `$n` carrying whether its produced value escapes. When
     * `$collecting`, mark escaping locals; otherwise stamp alloc kinds.
     */
    private function traverse(Node $n, bool $escCtx, bool $collecting): void
    {
        $k = $n->kind;

        if ($collecting) {
            if ($k === Node::KIND_LOAD_LOCAL && $escCtx) {
                $this->escaping[$n->name] = true;
            }
        } else {
            // Unified PhpArray has no arena path (every buffer is malloc'd),
            // so a confined array local — like a confined `new X()` — must be
            // rc-managed or it leaks every call (isOwnedObj only releases
            // RC_HEAP). Force RC_HEAP for ALL array literals (incl. an empty
            // `[]` that grows via set/append and carries no alloc effect node).
            // An array-typed `+` is the UNION operator: __mir_array_union hands
            // back a FRESH malloc'd array, exactly like a literal, so it needs
            // the same RC_HEAP treatment or every union leaks.
            $unionArr = $k === Node::KIND_ADD
                && $n->type->kind === \Compile\Mir\Type::KIND_ARRAY;
            // `(array)$x` builds its result with the malloc'ing array runtime
            // too (a property map, `[]`, `[$v]`): an arena verdict left the
            // local unowned and every cast leaked its array.
            $castArr = $n instanceof \Compile\Mir\Cast && $n->target === 'array';
            $uniArr = $k === Node::KIND_ARRAY_LIT || $unionArr || $castArr;
            if (($n->effects & \Compile\Mir\Effects::ALLOC) !== 0 || $uniArr) {
                // Objects are ALWAYS heap-allocated (emitNewObj has no arena
                // path), so a confined `new X()` local must still be rc-managed
                // — otherwise isOwnedObj never gives it a scope-exit release and
                // it leaks every call. Force RC_HEAP for objects; other allocs
                // (vec/assoc/string) keep the arena-eligible NoRefcount path.
                //
                // A unified array literal is normally forced RC_HEAP (no arena
                // path). Under Debug::$arenaArrays a NON-ESCAPING array whose
                // elements need NO per-element drop (plain int/float/bool
                // scalars) becomes arena: its release bails on the arena tag,
                // which is sound precisely because there is nothing to free per
                // element. Arrays with string / cell / nested-array / object
                // elements stay RC_HEAP (an arena outer whose release bails
                // would leak those owned heap payloads).
                // NEVER arena for a union: __mir_array_union allocates through
                // __mir_alloc_array_tagged (an rc-tagged buffer), not the arena.
                $arenaArr = $uniArr && !$unionArr && !$castArr && !$escCtx && $this->isArenaScalarArray($n);
                $forceHeap = $escCtx || $k === Node::KIND_NEW_OBJ || $k === Node::KIND_CLONE
                    || ($uniArr && !$arenaArr);
                $n->allocKind = $forceHeap
                    ? AllocationKind::RC_HEAP
                    : AllocationKind::NO_REFCOUNT;
            }
        }

        // ── escape sinks: value child(ren) escape ──
        if ($k === Node::KIND_RETURN) {
            $v = $n->value;
            if ($v !== null) { $this->traverse($v, true, $collecting); }
            return;
        }
        if ($k === Node::KIND_THROW) {
            $this->traverse($n->value, true, $collecting);
            return;
        }
        if ($k === Node::KIND_STORE_LOCAL) {
            $sl = $n;
            $val = $sl->value;
            // Aliasing a mutable container (`$b = $a` where $a is a
            // vec/assoc/obj) is unsafe to arena: the two locals share one
            // buffer, so growing one would move/free the other's pointer.
            // Force the source to escape (→ RcHeap) so arena only ever
            // holds un-aliased containers. Strings are exempt — immutable,
            // so a shared buffer is never relocated.
            if ($val->kind === Node::KIND_LOAD_LOCAL
                && $this->isMutableContainer($val->type)) {
                $this->traverse($val, true, $collecting);
                return;
            }
            // A string self-append (`$s = $s . rhs`, i.e. `.=`) must be
            // rc-heap, not arena: EmitLlvm lowers it to an in-place
            // __mir_str_append that needs rc==1 ownership and a scope-exit
            // release (an arena/immortal accumulator re-copies on every
            // append — the O(n²) trap — AND would leak the grown heap
            // buffer, which carries no arena bulk-free). Force escape so
            // the accumulator and its concat land on the rc heap.
            if ($this->isStringSelfAppend($sl)) {
                $this->escaping[$sl->name] = true;
                $this->traverse($val, true, $collecting);
                return;
            }
            $tgtEscapes = isset($this->escaping[$sl->name]);
            $this->traverse($val, $tgtEscapes, $collecting);
            // Empty-literal arena upgrade: a fresh `[]` (heap by its own empty
            // type) stored to a NON-escaping local whose converged type is a
            // scalar int-keyed vec becomes arena. Its appends then grow via the
            // arena realloc path; int keys / scalar values need no drop on the
            // release-bail. The loop arena-reset liveness check bounds RSS when
            // such a local is rebuilt each iteration.
            if (!$collecting
                && \Compile\Debug::$arenaArrays
                && $val->kind === Node::KIND_ARRAY_LIT
                && $val->allocKind === AllocationKind::RC_HEAP
                && !$tgtEscapes
                && isset($this->localArrayEligible[$sl->name])
                && $this->localArrayEligible[$sl->name] === true) {
                $val->allocKind = AllocationKind::NO_REFCOUNT;
            }
            return;
        }
        if ($k === Node::KIND_STORE_PROPERTY) {
            $sp = $n;
            $this->traverse($sp->object, false, $collecting);
            $this->traverse($sp->value, true, $collecting);
            return;
        }
        if ($k === Node::KIND_STORE_ELEMENT) {
            $se = $n;
            $this->traverse($se->array, false, $collecting);
            // The key may be retained by the container (assoc strdup-free
            // keys), so an allocated key escapes — conservatively RcHeap.
            $this->traverse($se->index, true, $collecting);
            $this->traverse($se->value, true, $collecting);
            // a nested write (`$this->d['L:' . $k][] = $v`) vivifies the outer levels: their keys are stored too
            for ($b = $se->array; $b instanceof \Compile\Mir\ArrayAccess_; $b = $b->array) {
                $this->traverse($b->index, true, $collecting);
            }
            return;
        }
        if ($k === Node::KIND_STORE_STATIC_PROP) {
            $this->traverse($n->value, true, $collecting);
            return;
        }
        // `static $t = [..]` parks its initialiser in a module global that
        // outlives the frame: an arena-eligible literal there was reclaimed at
        // the first arena_leave and its bytes handed to the next string concat.
        if ($k === Node::KIND_STATIC_LOCAL_DECL) {
            if ($n->init !== null) { $this->traverse($n->init, true, $collecting); }
            return;
        }
        if ($k === Node::KIND_STORE_DYN_PROP) {
            $sd = $n;
            $this->traverse($sd->object, false, $collecting);
            // The bag keeps the name by pointer. On the arena, `$k = "key$j"` in a loop reused one buffer,
            // so every iteration wrote the same key, and a returned object read a freed one.
            $this->traverse($sd->name, true, $collecting);
            $this->traverse($sd->value, true, $collecting);
            return;
        }

        // ── calls: every argument escapes — the callee may retain it —
        // EXCEPT a known non-retaining builtin (a pure reader returning a
        // scalar, which cannot alias its arg). Borrowing the arg keeps a
        // confined producer (a concat / substr temp passed to strlen / strpos)
        // on the arena instead of forcing it to the rc heap. */
        if ($k === Node::KIND_CALL) {
            $call = $n;
            $argEsc = !$this->isBorrowingBuiltin($call->function);
            foreach ($call->args as $a) { $this->traverse($a, $argEsc, $collecting); }
            return;
        }
        if ($k === Node::KIND_STATIC_CALL) {
            foreach ($n->args as $a) { $this->traverse($a, true, $collecting); }
            return;
        }
        if ($k === Node::KIND_NEW_OBJ) {
            foreach ($n->args as $a) { $this->traverse($a, true, $collecting); }
            return;
        }
        // `new $c(...)`: the constructor may keep an argument; the native resolver keeps the class name ({@see nameKept})
        if ($k === Node::KIND_NEW_DYN_OBJ) {
            $this->traverse($n->classExpr, $escCtx || self::nameKept(), $collecting);
            foreach ($n->args as $a) { $this->traverse($a, true, $collecting); }
            return;
        }
        if ($k === Node::KIND_CLONE) {
            $cl = $n;
            $this->traverse($cl->object, true, $collecting);
            foreach ($cl->withProps as $pair) { $this->traverse($pair->value, true, $collecting); }
            return;
        }
        if ($k === Node::KIND_METHOD_CALL) {
            $mc = $n;
            $this->traverse($mc->object, true, $collecting);
            foreach ($mc->args as $a) { $this->traverse($a, true, $collecting); }
            return;
        }
        if ($k === Node::KIND_INVOKE) {
            $iv = $n;
            if ($iv->callee instanceof \Compile\Mir\DynProp_ && self::nameKept()) {
                // `$o->{'set' . $k}()`: the method name is kept by the resolver ({@see nameKept})
                $this->traverse($iv->callee->object, true, $collecting);
                $this->traverse($iv->callee->name, true, $collecting);
            } else {
                $this->traverse($iv->callee, true, $collecting);
            }
            foreach ($iv->args as $a) { $this->traverse($a, true, $collecting); }
            return;
        }

        // ── aggregate / capture: element values escape into the container ──
        if ($k === Node::KIND_ARRAY_LIT) {
            foreach ($n->elements as $el) {
                // A KEY escapes into the container exactly as a value does —
                // `__mir_array_set_str` rc-retains it and the array outlives the
                // literal. Reading it as a non-escaping borrow put `"k" . $i`
                // in the ARENA, and `arena_leave` reclaimed it on the way out of
                // `function f(): array { return ["k" . $i => …]; }` — the caller
                // then read every key of every such map as the LAST one written
                // into the recycled buffer. KIND_STORE_ELEMENT has always passed
                // true here for the same reason.
                if ($el->key !== null) { $this->traverse($el->key, true, $collecting); }
                $this->traverse($el->value, true, $collecting);
            }
            return;
        }
        if ($k === Node::KIND_CLOSURE) {
            foreach ($n->captures as $c) { $this->traverse($c, true, $collecting); }
            return;
        }
        if ($k === Node::KIND_SPREAD) {
            $this->traverse($n->operand, true, $collecting);
            return;
        }

        // ── transparent: branches inherit the parent context ──
        // A cast whose operand already has the target representation is a
        // BORROW (`(string)$t` hands back $t itself), so the operand flows
        // wherever the cast does: `$keep[] = (string)$t` escapes $t. Read
        // as a plain child it stayed frame-confined, the loop's arena reset
        // recycled its bytes and every element of $keep read the last one.
        // (Hidden for a year by ApplyMemoryMode::demote's vec[string] pair —
        // it never matched a loop, so every loop body left the arena.)
        if ($k === Node::KIND_CAST) {
            $this->traverse($n->operand, $escCtx, $collecting);
            return;
        }
        if ($k === Node::KIND_TERNARY) {
            $t = $n;
            $this->traverse($t->cond, false, $collecting);
            if ($t->then !== null) { $this->traverse($t->then, $escCtx, $collecting); }
            $this->traverse($t->else_, $escCtx, $collecting);
            return;
        }
        if ($k === Node::KIND_NULLCOALESCE) {
            $nc = $n;
            $this->traverse($nc->left, $escCtx, $collecting);
            $this->traverse($nc->right, $escCtx, $collecting);
            return;
        }
        if ($k === Node::KIND_MATCH) {
            $m = $n;
            $this->traverse($m->subject, false, $collecting);
            foreach ($m->arms as $arm) {
                $conds = $arm->conds;
                if ($conds !== null) {
                    foreach ($conds as $c) { $this->traverse($c, false, $collecting); }
                }
                $this->traverse($arm->body, $escCtx, $collecting);
            }
            return;
        }

        // ── default: children are non-escaping reads ──
        foreach (Walk::children($n) as $c) { $this->traverse($c, false, $collecting); }
    }

    /**
     * The native backend resolves a dynamic class / method name through tables memoized by name (prelude/native/
     * callables.php, reflection.php): the name outlives the call, so a loop-arena `"K$i"` there was reused for the next
     * name, which then hit the stale row. The LLVM path's lookups keep nothing.
     */
    private static function nameKept(): bool
    {
        return \Manticore\CompileArgs::$backend === 'native';
    }

    /**
     * Builtins that only READ their arguments and return a SCALAR — they can't
     * retain or alias an arg past the call, so the arg stays frame-confined
     * (arena), not rc-heap. Conservative whitelist: under-marking escape is a
     * UAF, so list only proven pure scalar-returning readers. Excludes anything
     * that returns/stores the arg (substr, array_*, sprintf, …).
     */
    private function isBorrowingBuiltin(string $fn): bool
    {
        return $fn === 'strlen' || $fn === 'mb_strlen' || $fn === 'count' || $fn === 'sizeof'
            || $fn === 'strpos' || $fn === 'stripos' || $fn === 'strrpos' || $fn === 'strripos'
            || $fn === 'strcspn' || $fn === '__mc_crc32b'
            || $fn === '__mc_b64_ok' || $fn === '__mc_hex_ok'
            || $fn === 'str_contains' || $fn === 'str_starts_with' || $fn === 'str_ends_with'
            || $fn === 'substr_count' || $fn === 'ord'
            || $fn === 'strcmp' || $fn === 'strcasecmp' || $fn === 'strncmp' || $fn === 'strncasecmp'
            || $fn === 'is_string' || $fn === 'is_int' || $fn === 'is_integer' || $fn === 'is_array'
            || $fn === 'is_bool' || $fn === 'is_float' || $fn === 'is_null' || $fn === 'is_object'
            || $fn === 'is_numeric' || $fn === 'is_callable' || $fn === 'is_scalar'
            || $fn === 'gettype' || $fn === 'get_debug_type'
            || $fn === 'intval' || $fn === 'floatval' || $fn === 'boolval' || $fn === 'doubleval'
            || $fn === 'var_dump' || $fn === 'print_r' || $fn === 'printf';
    }

    /** `$s = $s . rhs` on a string local — the `.=` self-append shape. */
    private function isStringSelfAppend(\Compile\Mir\StoreLocal $sl): bool
    {
        $v = $sl->value;
        if ($v->kind !== Node::KIND_CONCAT
            || $v->type->kind !== \Compile\Mir\Type::KIND_STRING) {
            return false;
        }
        // ★ The LEFTMOST LEAF, not the immediate left — that is the one the
        // append mutates, and it is the rule {@see
        // InsertMemoryOps::collectSelfAppendedStrings} already walks. Reading
        // only `$v->left` saw `$s = $s . $x` and missed `$s = $s . $x . $y`:
        // the accumulator stayed ARENA, `__mir_str_append`'s grow arm moved it
        // to the rc heap on the first append, and `arena_leave` cannot free a
        // heap buffer — one leaked accumulator per call, which is the whole of
        // `json_encode($rows, JSON_PRETTY_PRINT)`.
        $leaf = $v;
        while ($leaf->kind === Node::KIND_CONCAT) { $leaf = $leaf->left; }
        return $leaf->kind === Node::KIND_LOAD_LOCAL
            && $leaf->type->kind === \Compile\Mir\Type::KIND_STRING
            && $leaf->name === $sl->name;
    }

    /**
     * Arena-eligible iff the array needs NO per-element AND no per-key drop:
     *  - VALUE element is a plain int / float / bool scalar (raw i64 / double
     *    slots — nothing to rc-release). String / cell / nested-array / object
     *    values are heap payloads an arena outer (whose release bails on the
     *    tag) would leak.
     *  - KEYS are int (vec, key===null) or explicitly int — NEVER string or
     *    cell. `__mir_array_set_str` rc-retains string keys; on an arena
     *    release-bail those retained heap-string keys would leak. Int keys are
     *    stored raw (no retain), so a vec that later promotes to a hashed
     *    INT-keyed map via a sparse key stays sound.
     * First cut of the arena-arrays epic: the numeric-array hot paths.
     */
    private function isArenaScalarArray(Node $n): bool
    {
        if (!\Compile\Debug::$arenaArrays) { return false; }
        return $this->isArenaEligibleType($n->type);
    }

    /** {@see isArenaScalarArray} on a raw type: flat int/float/bool value, int key. */
    private function isArenaEligibleType(?\Compile\Mir\Type $t): bool
    {
        if ($t === null || !$t->isArray()) { return false; }
        $el = $t->element;
        if ($el === null) { return false; }
        $ek = $el->kind;
        $scalarVal = $ek === \Compile\Mir\Type::KIND_INT
            || $ek === \Compile\Mir\Type::KIND_FLOAT
            || $ek === \Compile\Mir\Type::KIND_BOOL;
        if (!$scalarVal) { return false; }
        $key = $t->key;
        return $key === null || $key->kind === \Compile\Mir\Type::KIND_INT;
    }

    /**
     * An array type that PROVABLY needs heap (would leak under an arena
     * release-bail): a string / cell KEY (set_str rc-retains keys) OR a
     * concrete heap-payload VALUE (string / array / obj / closure / cell /
     * union element). An unknown / null element is NOT proven-heap — neutral.
     */
    private function isDefinitelyHeapArray(\Compile\Mir\Type $t): bool
    {
        if (!$t->isArray()) { return false; }
        $key = $t->key;
        if ($key !== null
            && ($key->kind === \Compile\Mir\Type::KIND_STRING
                || $key->kind === \Compile\Mir\Type::KIND_CELL)) {
            return true;
        }
        $el = $t->element;
        if ($el === null) { return false; }
        $ek = $el->kind;
        return $ek === \Compile\Mir\Type::KIND_STRING
            || $ek === \Compile\Mir\Type::KIND_ARRAY
            || $ek === \Compile\Mir\Type::KIND_OBJ
            || $ek === \Compile\Mir\Type::KIND_CLOSURE
            || $ek === \Compile\Mir\Type::KIND_CELL
            || $ek === \Compile\Mir\Type::KIND_UNION;
    }

    private function isMutableContainer(\Compile\Mir\Type $t): bool
    {
        $k = $t->kind;
        return $k === \Compile\Mir\Type::KIND_ARRAY
            || $k === \Compile\Mir\Type::KIND_OBJ;
    }
}
