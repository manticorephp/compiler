<?php

namespace Compile\Mir;

/**
 * `$b = $a` between array locals: does the store take an independent COPY?
 *
 * PHP arrays are values, so an assignment must separate the two names as soon
 * as either side is mutated. {@see \Compile\Mir\Passes\EmitLlvmLocals::
 * emitStoreLocal} answers that with a `__mir_array_copy` plus the adopt that
 * co-owns the copy's elements — and the answer decides OWNERSHIP, which is why
 * it cannot live only in the emitter:
 *
 *   copy  → the destination holds a FRESH rc=1 buffer it must release, and the
 *           source is untouched.
 *   alias → the destination is a borrow that must NOT be released, and the
 *           source must not be released twice.
 *
 * {@see \Compile\Mir\Passes\InsertMemoryOps} read the second answer for BOTH,
 * blocking the destination as "notowned" and the source as "vecalias", so
 * `$q = $r;` in a loop emitted no release at all for either name — 69 MB per
 * 200k iterations, and the largest row left in tools/prof/packleak.php.
 * One predicate, both readers, the way {@see AliasOwn} is one for the obj /
 * string alias contract.
 */
final class VecCopyOnAssign
{
    /**
     * The array locals mutated anywhere in `$body` — an append, an element
     * store, an `unset($a[$k])`, a by-ref builtin over argument 0, or an
     * element whose ADDRESS is taken. Over-approximate on purpose: a needless
     * copy is safe, a shared write is not.
     *
     * @return array<string, bool>
     */
    public static function mutatedLocals(Node $body): array
    {
        /** @var array<string, bool> $out */
        $out = [];
        self::scan($body, $out, false);
        return $out;
    }

    /**
     * The same scan with the static `isArray()` gate off: every local written
     * THROUGH as an array, whatever its declared type says. A `mixed` param the
     * body stores into (`$v[$k] = …`) is exactly the name {@see mutatedLocals}
     * cannot see — its base is a cell — and exactly the one that must take its
     * own share of the buffer before that store ({@see
     * \Compile\Mir\Passes\InsertMemoryOps}'s mutated-cell-param registration).
     *
     * @return array<string, bool>
     */
    public static function mutatedLocalsAnyType(Node $body): array
    {
        /** @var array<string, bool> $out */
        $out = [];
        self::scan($body, $out, true);
        return $out;
    }

    /**
     * Whether `$p` is COPIED on function entry: a by-value `array`-hinted param
     * the body element-stores into (`$p[$k] = …`, `$p[] = …`, `$p[0][] = …`)
     * or unsets an entry of (`unset($p[$k])`)
     * takes a private copy so the store never reaches the caller's buffer
     * ({@see \Compile\Mir\Passes\EmitLlvmModule}). That copy is a fresh rc=1
     * buffer the FRAME owns, so the same answer decides OWNERSHIP too: the
     * param enters OWNED and is dropped like any owned local
     * ({@see \Compile\Mir\Passes\OwnershipFlow}). Without the release
     * every call leaked the copy — `InferTypes` alone stranded a map per
     * mutated `array` param per call. A closure prologue copies the same way
     * (a closure CAPTURE is no array-hinted param); a generator's copies nothing.
     * A reference taken into the param writes the buffer too ({@see refTaken}).
     */
    public static function paramCopiedOnEntry(FunctionDef $fn, Param $p, bool $isClosure): bool
    {
        if ($fn->isGenerator) { return false; }
        if ($p->byRef || !$p->arrayHinted) { return false; }
        // A param typed CELL (`?array` with an `array<K, V>|null` docblock) is not an array buffer: it may hold the null
        // an omitted `?array` defaults to, and its element writes separate through the cell COW
        // (`__mir_array_cow_cell`, after the entry retain). Copied, the null came back an empty array — `$only !== null`
        // held for an omitted argument (#827) — and the copy was never released (OwnershipFlow owns no cell copy).
        if ($p->type->kind === \Compile\Mir\Type::KIND_CELL) { return false; }
        // (a reflection trampoline binds its args' elements on purpose: a REF cell writes through, a value is a throwaway)
        return self::storesInto($fn->body, $p->name) || self::mutatedByBuiltin($fn->body, $p->name)
            || self::refTaken($fn->body, $p->name, !\str_starts_with($fn->name, '__mc_rtramp_'));
    }

    /**
     * Whether a reference into `$name` is taken anywhere in `$n`: a by-ref `foreach` over it (scoped, or
     * rewritten into `$v = &$name[$k]`), an element reference `$r = &$name[…]`, or `$name` / an element
     * path rooted at it handed to a free function's by-ref parameter. Each writes through to the buffer,
     * so a by-value param must own a private copy first.
     */
    private static function refTaken(Node $n, string $name, bool $statics = true): bool
    {
        if ($n instanceof Foreach_ && $n->byRef && self::rootedAt($n->array, $name)) { return true; }
        if ($n instanceof RefAddr_ && $n->lvalue->kind === Node::KIND_ARRAY_ACCESS && self::rootedAt($n->lvalue, $name)) { return true; }
        if ($n instanceof RefCell_ && $n->refSource->kind === Node::KIND_ARRAY_ACCESS && self::rootedAt($n->refSource, $name)) { return true; }
        if ($n->kind === Node::KIND_CALL) {
            $c = self::asCall($n);
            $fname = $c->function;
            $mp = \strpos($fname, '$mono$');
            if ($mp !== false) { $fname = \substr($fname, 0, $mp); }
            $mask = self::$refMasks[$fname] ?? null;
            if ($mask !== null) {
                foreach ($c->args as $i => $arg) {
                    if (($mask[$i] ?? false) && self::rootedAt($arg, $name)) { return true; }
                }
            }
        }
        if ($statics && $n instanceof StaticCall_) {
            // a static method's by-ref parameter (`U::bump($a[0])` of `bump(array &$x)`)
            $mask = self::$refMasks[$n->class . '__' . $n->method] ?? null;
            if ($mask !== null) {
                foreach ($n->args as $i => $arg) {
                    if (($mask[$i] ?? false) && self::rootedAt($arg, $name)) { return true; }
                }
            }
        }
        if ($statics && $n instanceof \Compile\Mir\Invoke_) {
            // a computed callee (`$f($a[0])`): which target runs is known only at run time
            foreach ($n->args as $i => $arg) {
                if ((self::$dynRefUnion >> $i & 1) !== 0 && $arg->kind === Node::KIND_ARRAY_ACCESS && self::rootedAt($arg, $name)) { return true; }
            }
        }
        if ($statics && $n instanceof NewObj) {
            // a constructor's by-ref parameter (`new Section($a[1])` of `__construct(array &$sections)`), any declarer's
            $mask = self::$methodRefMasks['__construct'] ?? null;
            if ($mask !== null) {
                foreach ($n->args as $i => $arg) {
                    if (($mask[$i] ?? false) && self::rootedAt($arg, $name)) { return true; }
                }
            }
        }
        if ($statics && $n instanceof MethodCall_) {
            // an instance method's by-ref parameter (`$this->add($box[0])`): any declarer of the name answers, php
            // requires an override's by-ref-ness to match
            $mask = self::$methodRefMasks[$n->method] ?? null;
            if ($mask !== null) {
                foreach ($n->args as $i => $arg) {
                    if (($mask[$i] ?? false) && self::rootedAt($arg, $name)) { return true; }
                }
            }
        }
        foreach (Walk::children($n) as $ch) {
            if (self::refTaken($ch, $name, $statics)) { return true; }
        }
        return false;
    }

    /** `$name` itself or an element path `$name[…][…]`. */
    private static function rootedAt(Node $n, string $name): bool
    {
        while ($n->kind === Node::KIND_ARRAY_ACCESS) { $n = $n->array; }
        return $n->kind === Node::KIND_LOAD_LOCAL && self::asLoadLocal($n)->name === $name;
    }

    /** Whether `$name` (or an element path rooted at it) is argument 0 of a
     *  by-ref array builtin (`array_pop($p)`, `array_walk($p, …)`, `sort($p)`)
     *  anywhere in `$n` — an in-place write the caller's buffer must not see. */
    private static function mutatedByBuiltin(Node $n, string $name): bool
    {
        if ($n->kind === Node::KIND_CALL && \count($n->args) > 0 && self::mutatesArg0($n->function)) {
            $base = $n->args[0];
            while ($base->kind === Node::KIND_ARRAY_ACCESS) { $base = $base->array; }
            if ($base->kind === Node::KIND_LOAD_LOCAL && $base->name === $name) { return true; }
        }
        foreach (Walk::children($n) as $c) {
            if (self::mutatedByBuiltin($c, $name)) { return true; }
        }
        return false;
    }

    /**
     * Per-function by-ref parameter masks of the module being compiled, keyed
     * by the DECLARED name ({@see Passes\VivifyRefArgs} publishes them); a
     * monomorphised callee keeps its declaration's mask.
     * @var array<string, bool[]>
     */
    public static array $refMasks = [];

    /** Bit `i`: some function, method or closure takes argument `i` by reference (native dynamic calls; 0 otherwise). */
    public static int $dynRefUnion = 0;

    /**
     * Method name → by-ref mask over its ARGUMENTS (no `$this`), OR'd over every declaring class.
     * @var array<string, bool[]>
     */
    public static array $methodRefMasks = [];

    /** Whether the local `$name` is handed to a free function's BY-REF parameter
     *  anywhere in `$n`. */
    public static function passedByRef(Node $n, string $name): bool
    {
        if ($n->kind === Node::KIND_CALL) {
            $c = self::asCall($n);
            $fname = $c->function;
            $mp = \strpos($fname, '$mono$');
            if ($mp !== false) { $fname = \substr($fname, 0, $mp); }
            $mask = self::$refMasks[$fname] ?? null;
            if ($mask !== null) {
                $i = 0;
                foreach ($c->args as $arg) {
                    if (($mask[$i] ?? false) && $arg->kind === Node::KIND_LOAD_LOCAL
                        && self::asLoadLocal($arg)->name === $name) { return true; }
                    $i = $i + 1;
                }
            }
        }
        foreach (Walk::children($n) as $ch) {
            if (self::passedByRef($ch, $name)) { return true; }
        }
        return false;
    }

    private static function asCall(Node $n): Call { return $n; }

    private static function asLoadLocal(Node $n): LoadLocal { return $n; }

    /** Whether the local `$name` is the base of an element store anywhere in
     *  `$n` — mutated as an array, independent of its (possibly erased) type. */
    public static function storesInto(Node $n, string $name): bool
    {
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $base = $n->array;
            while ($base->kind === Node::KIND_ARRAY_ACCESS) {
                $base = $base->array;
            }
            if ($base->kind === Node::KIND_LOAD_LOCAL && $base->name === $name) {
                return true;
            }
        }
        // `unset($p[$k])` / `unset($p[$a][$b])` removes an entry IN PLACE —
        // the same write as a store, and without the entry copy it reached
        // the caller's buffer (`f($q)` took `'a'` out of the caller's `$q`).
        if ($n->kind === Node::KIND_UNSET) {
            foreach ($n->targets as $t) {
                if ($t->kind !== Node::KIND_ARRAY_ACCESS) { continue; }
                $base = $t;
                while ($base->kind === Node::KIND_ARRAY_ACCESS) { $base = $base->array; }
                if ($base->kind === Node::KIND_LOAD_LOCAL && $base->name === $name) { return true; }
            }
        }
        foreach (Walk::children($n) as $c) {
            if (self::storesInto($c, $name)) { return true; }
        }
        return false;
    }

    /**
     * Whether `$slotName = $value` must copy. Both names count: the copy is
     * needed when EITHER side is mutated later.
     *
     * @param array<string, bool> $mutated
     */
    public static function copies(Node $value, string $slotName, array $mutated): bool
    {
        return $value->kind === Node::KIND_LOAD_LOCAL
            && $value->type->isArray()
            && (isset($mutated[$value->name]) || isset($mutated[$slotName]));
    }

    /**
     * Whether php declares `$fn`'s FIRST parameter by reference over an array,
     * i.e. whether the call mutates the argument in place. Independent of HOW
     * the name is implemented here — a codegen builtin (`array_pop`), a prelude
     * body (`sort`) and a desugar (`array_multisort`) all mutate the caller's
     * array, and the copy-on-assign decision is about php's contract, not ours.
     *
     * The four cursor moves are in the list because php's internal pointer
     * lives IN the array value: `next($a)` writes the header.
     * `current` / `key` / `array_key_first` only read.
     */
    public static function mutatesArg0(string $fn): bool
    {
        $bare = $fn;
        // Monomorphize has already run, so a prelude body arrives as
        // `sort$mono$p0_vec_int` — cut the suffix, then the namespace.
        $m = \strpos($bare, '$mono$');
        if ($m !== false) { $bare = \substr($bare, 0, $m); }
        $p = \strrpos($bare, '\\');
        if ($p !== false) { $bare = \substr($bare, $p + 1); }
        foreach ([
            'array_multisort', 'array_pop', 'array_push', 'array_shift', 'array_splice',
            'array_unshift', 'array_walk', 'array_walk_recursive', 'arsort', 'asort',
            'each', 'end', 'krsort', 'ksort', 'natcasesort', 'natsort', 'next', 'prev',
            'reset', 'rsort', 'shuffle', 'sort', 'uasort', 'uksort', 'usort',
        ] as $k) {
            if ($k === $bare) { return true; }
        }
        return false;
    }

    /** @param array<string, bool> $out */
    private static function scan(Node $n, array &$out, bool $anyType): void
    {
        if ($n->kind === Node::KIND_CALL && \count($n->args) > 0) {
            // Shape first, NAME second: a kind compare is a word compare while
            // the name test is a walk of string equalities, and this pre-scan
            // visits every node of every function.
            $base = $n->args[0];
            // `array_pop($x[0])` mutates the ROOT local too.
            while ($base->kind === Node::KIND_ARRAY_ACCESS) { $base = $base->array; }
            if ($base->kind === Node::KIND_LOAD_LOCAL && ($anyType || $base->type->isArray())
                && self::mutatesArg0($n->function)) {
                $out[$base->name] = true;
            }
        }
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $arr = $n->array;
            if ($arr->kind === Node::KIND_LOAD_LOCAL && ($anyType || $arr->type->isArray())) {
                $out[$arr->name] = true;
            }
            // A NESTED element store (`$x[0][] = …`) mutates the root local too.
            $base = $arr;
            while ($base->kind === Node::KIND_ARRAY_ACCESS) { $base = $base->array; }
            if ($base->kind === Node::KIND_LOAD_LOCAL && ($anyType || $base->type->isArray())) {
                $out[$base->name] = true;
            }
        }
        // `unset($a[$k])` REMOVES an entry — a mutation exactly like a store,
        // and the one lvalue shape this scan did not see: `$b = $a;
        // unset($a['x']);` took no copy and the unset removed the entry from
        // `$b` as well (php keeps it).
        if ($n->kind === Node::KIND_UNSET) {
            foreach ($n->targets as $t) {
                if ($t->kind !== Node::KIND_ARRAY_ACCESS) { continue; }
                $base = $t;
                while ($base->kind === Node::KIND_ARRAY_ACCESS) { $base = $base->array; }
                if ($base->kind === Node::KIND_LOAD_LOCAL && ($anyType || $base->type->isArray())) {
                    $out[$base->name] = true;
                }
            }
        }
        // Taking an element's ADDRESS by reference can mutate the vec.
        if ($n->kind === Node::KIND_REF_ADDR) { self::markElemBase($n->lvalue, $out, $anyType); }
        if ($n->kind === Node::KIND_CALL) {
            foreach ($n->args as $a) { self::markElemBase($a, $out, $anyType); }
        }
        // An array local handed to a user function's BY-REF parameter is written
        // through by the callee: the same mutation the emitter records
        // ({@see \Compile\Mir\Passes\EmitLlvmMemory::collectByRefArrayArgs}), so the
        // ownership plan and the emitter agree on whether `$r = $set` copies.
        if (!$anyType && $n->kind === Node::KIND_CALL) {
            $fname = $n->function;
            $mp = \strpos($fname, '$mono$');
            if ($mp !== false) { $fname = \substr($fname, 0, $mp); }
            $mask = self::$refMasks[$fname] ?? null;
            if ($mask !== null) {
                $i = 0;
                foreach ($n->args as $a) {
                    if (($mask[$i] ?? false) && $a->kind === Node::KIND_LOAD_LOCAL && $a->type->isArray()) {
                        $out[$a->name] = true;
                    }
                    $i = $i + 1;
                }
            }
        }
        if ($n->kind === Node::KIND_INVOKE) {
            foreach ($n->args as $a) { self::markElemBase($a, $out, $anyType); }
        }
        if ($n->kind === Node::KIND_METHOD_CALL) {
            foreach ($n->args as $a) { self::markElemBase($a, $out, $anyType); }
        }
        if ($n->kind === Node::KIND_STATIC_CALL) {
            foreach ($n->args as $a) { self::markElemBase($a, $out, $anyType); }
        }
        foreach (Walk::children($n) as $c) { self::scan($c, $out, $anyType); }
    }

    /** @param array<string, bool> $out */
    private static function markElemBase(Node $a, array &$out, bool $anyType): void
    {
        if ($a->kind !== Node::KIND_ARRAY_ACCESS) { return; }
        $arr = $a->array;
        if ($arr->kind === Node::KIND_LOAD_LOCAL && ($anyType || $arr->type->isArray())) {
            $out[$arr->name] = true;
        }
    }
}
