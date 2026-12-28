<?php

/**
 * Pure-PHP implementations of PHP array std functions on top of the
 * compiler's inline vec/assoc primitives. Lives in the global
 * namespace so user code calling `in_array(...)` resolves directly.
 *
 * Where these still hit a compiler-emitted builtin path
 * (`tryCompileBuiltin`), that path wins — these only fire when the
 * compiler hands the call through as a regular user function.
 */

/**
 * `in_array` — today only the string-needle / string-haystack shape
 * is fully supported (the only one the bootstrap compiler exercises).
 *
 * `@param mixed[]` (NOT string[]) so the foreach value `$v` is a CELL, not a
 * string — otherwise `$v === $needle` compiles as a string-vs-cell compare and
 * a non-string cell value (null/int) mis-matches. A concrete haystack still
 * routes through the InlineClosures synthesis (this fallback is cell-only).
 *
 * @param mixed[] $haystack
 */
function in_array(mixed $needle, array $haystack, bool $strict = false): bool
{
    // Non-concrete fallback (a CONCRETE haystack routes through the precise
    // InlineClosures synthesis). `mixed` needle + bare-`array` haystack keep the
    // values as cells, so `==`/`===` dispatch by tag — correct for a
    // heterogeneous (null/int/string/…) haystack, not just strings (the old
    // `strcmp((string)$v, …)` faulted on a non-string cell value).
    if ($strict) {
        foreach ($haystack as $v) {
            if ($v === $needle) { return true; }
        }
        return false;
    }
    // Loose against a non-numeric string: string elements compare by bytes (the
    // numeric probe of `==` is the cost); other element types keep `==`.
    if (\is_string($needle) && !\is_numeric($needle)) {
        foreach ($haystack as $v) {
            if (\is_string($v)) {
                if ($v === $needle) { return true; }
            } elseif ($v == $needle) { return true; }
        }
        return false;
    }
    foreach ($haystack as $v) {
        if ($v == $needle) { return true; }
    }
    return false;
}

/**
 * `array_search` — non-concrete fallback (the InlineClosures per-call synthesis
 * only fires on a CONCRETE haystack). String-needle / value shape: both sides go
 * through libc strcmp so bytes are compared, not pointers. Returns the matching
 * key or false. Mirrors {@see in_array}.
 *
 * `mixed` needle + bare-`array` haystack keep values as cells so `==`/`===`
 * dispatch by tag — a non-concrete ASSOC (string-key result) and STRICT search
 * both work now; a concrete haystack still routes through the InlineClosures
 * synthesis. Returns the matching key (int or string) or false.
 *
 * @param mixed[] $haystack  (cell values → tag-dispatched compare; see in_array)
 * @return int|string|false
 */
function array_search(mixed $needle, array $haystack, bool $strict = false): int|string|false
{
    if ($strict) {
        foreach ($haystack as $k => $v) {
            if ($v === $needle) { return $k; }
        }
        return false;
    }
    if (\is_string($needle) && !\is_numeric($needle)) {
        foreach ($haystack as $k => $v) {
            if (\is_string($v)) {
                if ($v === $needle) { return $k; }
            } elseif ($v == $needle) { return $k; }
        }
        return false;
    }
    foreach ($haystack as $k => $v) {
        if ($v == $needle) { return $k; }
    }
    return false;
}

function array_key_exists(int|string $key, array $arr): bool
{
    // Shadowed by the codegen builtin at every direct call; this body serves a
    // dynamic call. A present non-NULL value answers from one hash probe; only
    // an absent key or a NULL value pays the scan.
    if (isset($arr[$key])) { return true; }
    // php normalises a canonical decimal string key to an int key.
    if (\is_string($key) && (string)(int)$key === $key) { $key = (int)$key; }
    foreach ($arr as $k => $_) {
        if ($k === $key) { return true; }
    }
    return false;
}

/** @return array<int,int|string> */
function array_keys(array $array): array
{
    $out = [];
    foreach ($array as $k => $_) {
        $out[] = $k;
    }
    return $out;
}

function array_values(array $arr): array
{
    $out = [];
    foreach ($arr as $v) {
        $out[] = $v;
    }
    return $out;
}

// array_merge / array_slice / array_map / array_filter live in prelude/array_fns.php
// (PRELUDE-injected), NOT here: as a stdlib extern the `array` param's element
// erases to unknown, so re-stored values read back as garbage (a raw int → a
// denormal float under NaN-boxing) and a callback crosses the closure ABI. In
// the prelude, call-site element inference types the param + result. Same reason
// as array_reverse / array_reduce / sort / usort. Gated in Main.

// `reset` / `end` are NOT here any more, and neither are `current` / `key` /
// `next` / `prev`: the whole internal-pointer family is a CODEGEN BUILTIN
// (EmitLlvmBuiltins::biArrayCursor). They read and write php's cursor in the
// array header (flags bits 36-63), which a PHP-level helper cannot reach — and
// the old walking `reset`/`end` could not move the cursor at all, so a
// following `current()` disagreed with them.

// These two bodies are the FALLBACK only — the one reached across a `.o.sig`,
// for a callable-string dispatch, where there is no header to read a cursor
// from. They answer from the first entry and are honest about the rest.
//
// BY VALUE, as Zend declares them: php stopped taking current/key by reference
// in 8.1, and only next/prev/reset/end still take one — because only those four
// move the cursor, and only they COW (biArrayCursor's `$moves`). A by-ref
// declaration demanded an lvalue the language does not, reached the vivifying
// element-slot path on `key($a['k'])` (a write php never performs on a pure
// read), and marked the caller's array as escaping for no reason.
function current(array $arr): mixed
{
    foreach ($arr as $v) { return $v; }
    return false;
}

function key(array $arr): mixed
{
    foreach ($arr as $k => $v) { return $k; }
    return null;
}

/**
 * `array_is_list` — true iff `$a`'s keys are the integers 0..n-1 in order
 * (an empty array is a list). A cell key is cast to int for the index check
 * to avoid a cell-vs-int strict compare.
 *
 * @param mixed[] $a
 */
function array_is_list(array $a): bool
{
    $i = 0;
    foreach ($a as $k => $v) {
        if (!is_int($k) || (int)$k !== $i) { return false; }
        $i = $i + 1;
    }
    return true;
}

/**
 * Bootstrap twins of the bulk list builtins (`__mc_fast_list`, `__mc_fast_cat`,
 * `__mc_list_range_into`, `__mc_list_cat_into`; see prelude/array_fns.php). A compiler
 * that does not know them answers "not applicable", so the prelude takes its
 * element-by-element path and the range / cat twins never run.
 *
 * @param mixed[] $a
 */
function __mc_fast_list(array $a): bool { return false; }

/**
 * Bootstrap twin of the `__mc_int_seq` builtin: `$n` ints from `$from` by `$step`.
 *
 * @return int[]
 */
function __mc_int_seq(int $from, int $step, int $n): array
{
    $out = [];
    for ($i = 0; $i < $n; $i = $i + 1) { $out[] = $from + $i * $step; }
    return $out;
}

/**
 * `sort($a)` (default flags, `$a` a list) when every element is an int: true and `$a` sorted, else false (the caller's
 * merge sort). A codegen builtin on LLVM; this body is the native path and the bootstrap twin: the ints go into a raw
 * buffer, are sorted there (insertion-sorted runs of 16, then bottom-up merges between two buffers) and written back.
 * @param mixed[] $a
 */
function __mc_sort_native(array &$a): bool
{
    if (\__mc_sort_ints_raw($a)) { return true; }
    $n = \count($a);
    foreach ($a as $x) {
        if (!\is_int($x)) { return false; }
    }
    $bs = \Runtime\Unsafe\str_alloc(8 * $n);
    $ts = \Runtime\Unsafe\str_alloc(8 * $n);
    $src = \Runtime\Unsafe\addr($bs);
    $dst = \Runtime\Unsafe\addr($ts);
    $i = 0;
    foreach ($a as $x) {
        \Runtime\Unsafe\store_i64($src, $i, (int)$x);
        $i = $i + 8;
    }
    $end = 8 * $n;
    for ($lo = 0; $lo < $end; $lo = $lo + 128) {
        $hi = $lo + 128 < $end ? $lo + 128 : $end;
        for ($j = $lo + 8; $j < $hi; $j = $j + 8) {
            $v = \Runtime\Unsafe\load_i64($src, $j);
            $k = $j;
            while ($k > $lo) {
                $u = \Runtime\Unsafe\load_i64($src, $k - 8);
                if ($u <= $v) { break; }
                \Runtime\Unsafe\store_i64($src, $k, $u);
                $k = $k - 8;
            }
            \Runtime\Unsafe\store_i64($src, $k, $v);
        }
    }
    for ($w = 128; $w < $end; $w = $w * 2) {
        for ($lo = 0; $lo < $end; $lo = $lo + 2 * $w) {
            $mid = $lo + $w < $end ? $lo + $w : $end;
            $hi = $mid + $w < $end ? $mid + $w : $end;
            $l = $lo;
            $r = $mid;
            $k = $lo;
            while ($l < $mid && $r < $hi) {
                $x1 = \Runtime\Unsafe\load_i64($src, $l);
                $x2 = \Runtime\Unsafe\load_i64($src, $r);
                if ($x1 <= $x2) {
                    \Runtime\Unsafe\store_i64($dst, $k, $x1);
                    $l = $l + 8;
                } else {
                    \Runtime\Unsafe\store_i64($dst, $k, $x2);
                    $r = $r + 8;
                }
                $k = $k + 8;
            }
            \Runtime\Unsafe\copy(\Runtime\Unsafe\offset($dst, $k), \Runtime\Unsafe\offset($src, $l), $mid - $l);
            $k = $k + $mid - $l;
            \Runtime\Unsafe\copy(\Runtime\Unsafe\offset($dst, $k), \Runtime\Unsafe\offset($src, $r), $hi - $r);
        }
        $t = $src;
        $src = $dst;
        $dst = $t;
    }
    for ($i = 0; $i < $n; $i = $i + 1) {
        $a[$i] = \Runtime\Unsafe\load_i64($src, 8 * $i);
    }
    return true;
}

/**
 * `$a` sorted in place and true when its buffer is a packed list of raw ints, else false and `$a` untouched. A native
 * builtin (ArrayRuntime::SORT_INT); this body is the twin for LLVM and the bootstrap.
 * @param mixed[] $a
 */
function __mc_sort_ints_raw(array &$a): bool { return false; }

/**
 * `sort()` / `rsort()` (`$desc` 1) of a list of strings under SORT_STRING: true with `$arr` sorted. Native lowers it to a
 * byte-compare merge sort over the raw pointers; this body is the twin for LLVM and the bootstrap.
 * Lives in the stdlib beside `__mc_sort_ints_raw`: as a prelude body the old compiler's usort clone widened its list to cells
 * @param mixed[] $a
 */
function __mc_sort_strs_raw(array &$a, int $fold, int $desc): bool { return false; }


/** @param mixed[] $a */
function __mc_sort_assoc(array &$a, int $byValue, int $reverse): bool { return false; }

/**
 * Bootstrap twin of the `__mc_search` builtin: strict `array_search`.
 * @param mixed[] $a
 */
function __mc_search(mixed $n, array $a): mixed
{
    foreach ($a as $k => $v) {
        if ($v === $n) { return $k; }
    }
    return false;
}

/** @param mixed[] $a */
function __mc_fast_cat(array $a): bool { return false; }

/**
 * @param mixed[] $out
 * @param mixed[] $a
 */
function __mc_list_range_into(array &$out, array $a, int $from, int $to, bool $rev): void {}

/**
 * @param mixed[] $out
 * @param mixed[] $a
 */
function __mc_list_cat_into(array &$out, array $a): void {}

/**
 * @param mixed[] $out
 * @param mixed[] $a
 */
function __mc_str_keys_into(array &$out, array $a): bool { return false; }

/**
 * Bootstrap twin of the codegen test for an array containing reference slots.
 * @param mixed[] $arr
 */
function __mc_array_has_refs(array $arr): bool { return false; }

/**
 * The bootstrap twin of the `__mc_array_reindex` codegen builtin (the sort
 * family's renumbering of a non-list array); a compiler that knows the
 * builtin never calls it.
 *
 * @param mixed[] $arr
 */
function __mc_array_reindex(array &$arr): void
{
    if (!\array_is_list($arr)) {
        $arr = \array_values($arr);
    }
}

/**
 * Return the values of `$a` in reverse order, reindexed from 0 (1:1 with
 * PHP `array_reverse` for a positional list).
 *
 * @param mixed[] $a
 * @return mixed[]
 */
// `array_reverse` / `array_pad` deliberately omitted here: as stdlib externs
// their `array` param's element erases to unknown, so they re-store RAW
// elements into the result. Under canonical NaN-boxing a raw int (0 header) is
// misread as a double — a 1-arg copy no longer survives the way it did when
// tag-0 meant int. They live in the PRELUDE (`prelude/array_fns.php`), injected
// when the program names them, where call-site element inference types the
// param and the result rides the element type. Mirrors usort / array_reduce.

// `array_key_first` / `array_key_last` are NOT here: they are codegen
// builtins ({@see \Compile\Mir\Passes\EmitLlvmBuiltins} → biArrayEndpoint),
// so they read the key channel directly instead of paying a PHP-level
// walk. Do not add PHP-level shadows — the builtin already wins.

/**
 * `range(start, end, step)` — an inclusive list ascending or descending (the
 * step is taken as its magnitude).
 *
 * Three shapes, as in PHP: INT when both ends and the step are integral, FLOAT
 * when any of them is not, and CHARACTER when both ends are single-character
 * strings (`range('a','e')`, `range("1","3")` too). The float branch counts iterations
 * up front rather than accumulating `$i += $step`, so rounding drift cannot
 * add or drop a final element.
 */
function range(int|float|string $start, int|float|string $end, int|float $step = 1): array
{
    if (\is_string($start) && \is_string($end)
        && \strlen($start) === 1 && \strlen($end) === 1) {
        return __mc_range_char($start, $end, (int)$step);
    }
    $fs = (float)$start;
    $fe = (float)$end;
    $fstep = (float)$step;
    if ($fstep < 0) { $fstep = -$fstep; }
    if ($fstep === 0.0) { $fstep = 1.0; }
    $isFloat = !__mc_range_integral($start) || !__mc_range_integral($end)
        || (float)(int)$fstep !== $fstep;
    if (!$isFloat) {
        $out = [];
        $s = (int)$fstep;
        $a = \is_int($start) ? (int)$start : (int)$fs;
        $b = \is_int($end) ? (int)$end : (int)$fe;
        $span = $a <= $b ? $b - $a : $a - $b;
        if ($span < 0 || \intdiv($span, $s) >= 1073741823) {
            // php's HT_MAX_SIZE: the list is refused before it is built
            $cnt = $span < 0 ? \PHP_INT_MAX : \intdiv($span, $s);
            throw new \ValueError('The supplied range exceeds the maximum array size by ' . ($cnt - 1073741823) . ' elements: start='
                . $a . ', end=' . $b . ', step=' . $s . '. Calculated size: ' . $cnt . '. Maximum size: 1073741824.');
        }
        if ($span >= 0 && $span < 4611686018427387904) {
            return __mc_int_seq($a, $a <= $b ? $s : -$s, intdiv($span, $s) + 1);
        }
        if ($a <= $b) {
            for ($i = $a; $i <= $b; $i = $i + $s) { $out[] = $i; }
        } else {
            for ($i = $a; $i >= $b; $i = $i - $s) { $out[] = $i; }
        }
        return $out;
    }
    $span = $fs <= $fe ? $fe - $fs : $fs - $fe;
    if ($span / $fstep >= 1073741823.0) {
        throw new \ValueError('The supplied range exceeds the maximum array size by ' . \sprintf('%.1F', \floor($span / $fstep) + 1.0 - 1073741824.0)
            . ' elements: start=' . \sprintf('%.1F', $fs) . ', end=' . \sprintf('%.1F', $fe) . ', step=' . \sprintf('%.1F', $fstep) . '. Max size: 1073741824');
    }
    $n = (int)($span / $fstep);
    $out = [];
    $i = 0;
    while ($i <= $n) {
        $out[] = $fs <= $fe ? $fs + $fstep * $i : $fs - $fstep * $i;
        $i = $i + 1;
    }
    return $out;
}

/** Whether a range endpoint is an integer value (an int, or a float with no
 *  fractional part — `range(1.0, 3.0)` is an INT range in PHP). */
function __mc_range_integral(int|float|string $v): bool
{
    if (\is_int($v)) { return true; }
    if (\is_float($v)) { return (float)(int)$v === $v; }
    return (string)(int)$v === $v;
}

/**
 * `range('a', 'e')` — the character form, ascending or descending.
 *
 * @return string[]
 */
function __mc_range_char(string $start, string $end, int $step): array
{
    $a = \ord($start);
    $b = \ord($end);
    $s = $step < 0 ? -$step : $step;
    if ($s === 0) { $s = 1; }
    $out = [];
    if ($a <= $b) {
        for ($i = $a; $i <= $b; $i = $i + $s) { $out[] = \chr($i); }
    } else {
        for ($i = $a; $i >= $b; $i = $i - $s) { $out[] = \chr($i); }
    }
    return $out;
}

/**
 * `count($x, COUNT_RECURSIVE)` — every element, plus every element of every
 * nested array, at any depth. `count` itself is a codegen builtin that reads the
 * live length straight out of the header and ignores a mode argument, so
 * LowerExprs rewrites the non-zero-mode call into this instead of growing the
 * builtin.
 *
 * `$arr` is `mixed`, NOT `array`: a foreach over a bare-`array` stdlib param
 * leaves the values RAW, and this needs the tag to ask `is_array`. A cell
 * subject yields cell values and recurses on the tag alone — no element repr is
 * ever needed, which is why this one CAN live in the stdlib .o.
 */
function __mc_count_recursive(mixed $arr): int
{
    // a Countable answers ->count() for every mode (the LLVM emitter intercepts it by name; the native backend runs this body)
    if ($arr instanceof \Countable) { return $arr->count(); }
    $n = 0;
    foreach ($arr as $v) {
        $n = $n + 1;
        if (\is_array($v)) { $n = $n + __mc_count_recursive($v); }
    }
    return $n;
}

/**
 * `count($x, $mode)` where `$mode` is not an int literal — LowerExprs cannot
 * fold the choice, so it is made here. Both arms exist already; this is only
 * the dispatch, and it is deliberately NOT the fast path: a literal mode never
 * reaches it.
 *
 * A Countable receiver never reaches this body either — the emitter intercepts
 * the call by name and answers `->count()` for both modes, the way php does
 * ({@see EmitLlvmBuiltins::biCountableModeCall}).
 */
function __mc_count_mode(mixed $arr, int $mode): int
{
    if ($arr instanceof \Countable) { return $arr->count(); }
    if ($mode === 0) { return \count($arr); }
    return __mc_count_recursive($arr);
}

/**
 * `array_fill(start, count, value)` — `count` copies of `value` keyed from
 * `start` (non-negative start → a positional list).
 *
 * @param mixed $value
 */
function array_fill(int $start, int $count, mixed $value): array
{
    if ($count < 0) {
        throw new \ValueError('array_fill(): Argument #2 ($count) must be greater than or equal to 0');
    }
    $out = [];
    if ($count === 0) { return $out; }
    $out[$start] = $value;
    $i = 1;
    if ($start < 0) {
        // an append after a negative key continues from 0 here, php 8.3+ from start + 1
        while ($i < $count) { $out[$start + $i] = $value; $i = $i + 1; }
        return $out;
    }
    while ($i < $count) {
        $out[] = $value;
        $i = $i + 1;
    }
    return $out;
}

/**
 * The int form: a list of ints is one counted store loop in a presized buffer.
 * A separate overload, not a branch of the general body: that body appends
 * cells, so its return would box this raw int list element by element.
 *
 * @return int[]
 */
#[\Manticore\Attr\Overload('array_fill')]
function array_fill__int(int $start, int $count, int $value): array
{
    if ($count < 0) {
        throw new \ValueError('array_fill(): Argument #2 ($count) must be greater than or equal to 0');
    }
    if ($start === 0) { return \__mc_int_seq($value, 0, $count); }
    $out = [];
    for ($i = 0; $i < $count; $i = $i + 1) { $out[$start + $i] = $value; }
    return $out;
}

// usort / array_reduce / array_flip / array_combine / array_count_values are
// NOT defined here on purpose. As stdlib externs their `array` param's element
// erases to unknown, so a dynamic callback receives a RAW value while an
// untyped closure param is a cell → a tag-dispatch on raw bits crashes (a
// 2-arg callback / mixed fold-carry; a 1-arg int callback only survives because
// a small int's tag is 0). The fix is to PRELUDE-INJECT these (compile them with
// the user program like the SPL classes), where call-site element inference
// types the param and the in-module closure ABI matches. Follow-up.

// `array_column` lives in prelude/array_fns.php: compiled with the program it types
// its rows, where a stdlib body had every call site rebuild the whole input as cells.

/**
 * The `array_keys($arr, $search_value, $strict)` form — the keys whose value
 * matches `$search_value`. Split out of the codegen builtin (which only handles
 * the all-keys form) and called by it with `$strict` always passed explicitly,
 * so no default-padding is needed at the call site.
 *
 * `$arr` is `mixed`, NOT `array`: a foreach over a bare-`array` param leaves the
 * VALUES raw (only the key is re-tagged), so `$v == $search` would compare a raw
 * element against a boxed needle by bits. A cell subject yields cell values, and
 * the builtin boxes the argument (rebuilding a raw vec into a cell vec) for it.
 * @return mixed[]
 */
function __mc_array_keys_search(mixed $arr, mixed $search, bool $strict): array
{
    /** @var mixed[] $out */
    $out = [];
    foreach ($arr as $k => $v) {
        if ($strict) {
            if ($v === $search) { $out[] = $k; }
        } else {
            if ($v == $search) { $out[] = $k; }
        }
    }
    return $out;
}

/**
 * Whether an int survives the round trip through a double — php's rule for
 * letting an int take part in the dedicated double compare of min/max
 * (`zend_dval_to_lval_silent((double) $v) == $v`); a larger one is compared
 * by the generic path instead.
 */
function __mc_minmax_exact(int $v): bool
{
    $d = (float)$v;
    return $d >= -9.2233720368547758E18 && $d < 9.2233720368547758E18 && (int)$d === $v;
}

/**
 * `min($arr)` / `max($arr)` — the smallest / largest ELEMENT of a single array
 * argument, php's `zend_hash_minmax`: the running winner is replaced when
 * `winner <=> element` is `> 0` (min) / `< 0` (max). `$arr` is `mixed` so the
 * foreach yields CELL values — a bare-`array` param leaves them raw, and the
 * comparison would read a boxed element by bits. The builtin boxes the argument.
 *
 * The accumulator is seeded from the first ELEMENT, never from `null`: a
 * `null|T` local types as NON-null, so the return coercion boxed an
 * already-boxed cell a second time and var_dump printed the box's own bits.
 * @return mixed
 */
function __mc_minmax_of(mixed $arr, bool $isMax): mixed
{
    $fn = $isMax ? 'max' : 'min';
    if (!\is_array($arr)) {
        throw new \TypeError($fn . '(): Argument #1 ($value) must be of type array, ' . \get_debug_type($arr) . ' given');
    }
    /** @var mixed[] $vals */
    $vals = [];
    foreach ($arr as $v) { $vals[] = $v; }
    $n = \count($vals);
    if ($n === 0) {
        throw new \ValueError($fn . '(): Argument #1 ($value) must contain at least one element');
    }
    $acc = $vals[0];
    for ($i = 1; $i < $n; $i = $i + 1) {
        $v = $vals[$i];
        $c = $acc <=> $v;
        if ($isMax ? $c < 0 : $c > 0) { $acc = $v; }
    }
    return $acc;
}

/**
 * A direct two-argument `max($l, $r)` / `min($l, $r)` whose operands are not
 * all ints / floats / strings: php's FRAMELESS body. Two numbers (an int only
 * when it is exact as a double) compare as doubles — `max` keeps the left when
 * `l >= r`, `min` when `l < r`, so a tie or a NAN hands back the RIGHT for
 * `min` and the NAN side decides for `max`; anything else by `<=>` the same way.
 * @return mixed
 */
function __mc_minmax2(mixed $l, mixed $r, bool $isMax): mixed
{
    if ((\is_int($l) || \is_float($l)) && (\is_int($r) || \is_float($r))) {
        if (\is_int($l) && \is_int($r)) {
            if ($isMax) { return $l >= $r ? $l : $r; }
            return $l < $r ? $l : $r;
        }
        if ((\is_float($l) || __mc_minmax_exact($l)) && (\is_float($r) || __mc_minmax_exact($r))) {
            $ld = (float)$l;
            $rd = (float)$r;
            if ($isMax) { return $ld >= $rd ? $l : $r; }
            return $ld < $rd ? $l : $r;
        }
    }
    $c = $l <=> $r;
    if ($isMax) { return $c >= 0 ? $l : $r; }
    return $c < 0 ? $l : $r;
}

/**
 * `max(a, b, c, …)` / `min(…)` — and any spread call, which never takes the
 * frameless body — over a list of two or more: php's variadic loop. An int
 * first operand runs the int compare, a float one (or an int meeting an exact
 * float) the double compare, and the first operand neither covers switches to
 * `<=>` for the rest; each replaces the winner only on a STRICT win.
 * @param mixed[] $args
 * @return mixed
 */
function __mc_minmax_n(array $args, bool $isMax): mixed
{
    $n = \count($args);
    $acc = $args[0];
    $mode = \is_int($acc) ? 0 : (\is_float($acc) ? 1 : 2);
    $lv = \is_int($acc) ? $acc : 0;
    $dv = \is_float($acc) ? $acc : 0.0;
    for ($i = 1; $i < $n; $i = $i + 1) {
        $v = $args[$i];
        if ($mode === 0) {
            if (\is_int($v)) {
                if ($isMax ? $lv < $v : $lv > $v) { $lv = $v; $acc = $v; }
                continue;
            }
            if (\is_float($v) && __mc_minmax_exact($lv)) {
                $dv = (float)$lv;
                $mode = 1;
            } else {
                $mode = 2;
            }
        }
        if ($mode === 1) {
            if (\is_float($v)) {
                if ($isMax ? $dv < $v : $dv > $v) { $dv = $v; $acc = $v; }
                continue;
            }
            if (\is_int($v) && __mc_minmax_exact($v)) {
                $fv = (float)$v;
                if ($isMax ? $dv < $fv : $dv > $fv) { $dv = $fv; $acc = $v; }
                continue;
            }
            $mode = 2;
        }
        $c = $v <=> $acc;
        if ($isMax ? $c > 0 : $c < 0) { $acc = $v; }
    }
    return $acc;
}

/**
 * `min(...$pack)` / `max(...$pack)`: one element is the single-array form over
 * THAT element (a non-array is php's TypeError), two or more are the variadic
 * loop, none is php's ArgumentCountError.
 * @return mixed
 */
function __mc_minmax_spread(mixed $pack, string $fn): mixed
{
    /** @var mixed[] $vals */
    $vals = [];
    foreach ($pack as $v) { $vals[] = $v; }
    $n = \count($vals);
    if ($n === 0) {
        throw new \ArgumentCountError($fn . '() expects at least 1 argument, 0 given');
    }
    if ($n === 1) {
        return __mc_minmax_of($vals[0], $fn === 'max');
    }
    return __mc_minmax_n($vals, $fn === 'max');
}

/**
 * The `+` array-union operator: every key of $a, then each key of $b that $a
 * does NOT already have (first-wins, and int keys are NOT renumbered — unlike
 * array_merge). A fresh array is built so neither operand is mutated.
 * @param array<int|string, mixed> $a
 * @param array<int|string, mixed> $b
 * @return array<int|string, mixed>
 */
function __mir_array_union(array $a, array $b): array
{
    $out = [];
    foreach ($a as $k => $v) { $out[$k] = $v; }
    foreach ($b as $k => $v) {
        if (!\array_key_exists($k, $out)) { $out[$k] = $v; }
    }
    return $out;
}

/**
 * The enclosing frame's full argument vector: its declared parameters followed
 * by whatever the caller wrote past them.
 *
 * Two sources because they have two different lifetimes — a parameter is a live
 * local whose CURRENT value php reports, while an overflow argument exists only
 * as the value the caller pushed.
 *
 * @param array<int, mixed> $declared
 * @param array<int, mixed> $extra
 * @return array<int, mixed>
 */
function __mc_func_args_join(#[\Manticore\Attr\CellArg] array $declared, #[\Manticore\Attr\CellArg] array $extra): array
{
    $out = [];
    foreach ($declared as $v) { $out[] = $v; }
    foreach ($extra as $v) { $out[] = $v; }
    return $out;
}

/**
 * `func_num_args()` of a variadic frame: its fixed parameters plus the positional arguments the variadic took; with
 * none taken, what the caller wrote ($taken, at most $fixed).
 *
 * @param array<int|string, mixed> $rest
 */
function __mc_variadic_argc(int $taken, int $fixed, #[\Manticore\Attr\CellArg] array $rest): int
{
    $n = 0;
    foreach ($rest as $k => $v) { if (\is_int($k)) { $n = $n + 1; } }
    return $n > 0 ? $fixed + $n : (($taken < $fixed) ? $taken : $fixed);
}

/**
 * `func_get_args()` — the first $n of the enclosing frame's argument vector.
 *
 * The compiler lowers the call to this, handing over every DECLARED parameter
 * of the frame plus the count the caller actually wrote
 * ({@see \Compile\Mir\Passes\LowerExprs}). Slicing here rather than at the call
 * site keeps the emitted code one call wide.
 *
 * @param array<int, mixed> $all
 * @return array<int, mixed>
 */
function __mc_func_get_args(#[\Manticore\Attr\CellArg] array $all, int $n): array
{
    $out = [];
    $i = 0;
    foreach ($all as $v) {
        if ($i >= $n) { break; }
        $out[] = $v;
        $i = $i + 1;
    }
    return $out;
}

/**
 * `func_get_arg($i)` — one slot of that same vector.
 *
 * php throws a ValueError (NOT an ArgumentCountError — measured against the
 * interpreter) both for a negative index and for one at or past the number of
 * arguments the caller actually passed, so a defaulted parameter the caller
 * omitted is out of range even though its local holds a value.
 *
 * @param array<int, mixed> $all
 */
function __mc_func_get_arg(#[\Manticore\Attr\CellArg] array $all, int $n, int $i): mixed
{
    if ($i < 0 || $i >= $n) {
        throw new \ValueError(
            'func_get_arg(): Argument #1 ($position) must be less than the number of'
            . ' the arguments passed to the currently executed function'
        );
    }
    $idx = 0;
    foreach ($all as $v) {
        if ($idx === $i) { return $v; }
        $idx = $idx + 1;
    }
    return null;
}

/** `key_exists()` — the alias of array_key_exists(). */
function key_exists(int|string $key, array $array): bool
{
    return \array_key_exists($key, $array);
}