<?php

/**
 * Callback / element-typed array functions, injected as a PRELUDE (compiled
 * WITH the user program) when the program references them — see Main.php gating
 * and LowerFromAst::$arrayFnsSrc.
 *
 * They can NOT live in the separately-linked stdlib `.o`: there the bare-`array`
 * param's element erases to unknown, so a dynamic callback would receive a raw
 * value while an untyped closure param is a cell (a tag-dispatch on raw bits
 * crashes), and a typed `>` / strcmp can't read a boxed element. Compiled with
 * the user program, call-site element inference types the `array` param and the
 * in-module closure ABI matches.
 *
 * The sorts mutate the by-ref `$arr` IN PLACE by integer index (no
 * array_values, which would re-box elements into a vec[cell]). They assume a
 * list input (the dominant usort/sort case); insertion sort keeps it small-N
 * friendly. sort/rsort order with `>` / `<` (int numeric, string via strcmp).
 *
 * Multi-type call groups are handled by monomorphization (Passes\Monomorphize):
 * `array_map` over int[] in one place and string[] in another specializes into
 * `array_map$mono$p1_vec_int` / `$p1_vec_str`, each with a concrete element type
 * (no erasure, no cell), so the worklist + closure ABI render every element type
 * correctly. A single-type call group keeps the all-agree-inferred original.
 *
 * KNOWN LIMITS (shared by every prelude callback fn, NOT specific to these):
 *  - A string function-name callable (`array_map('strtoupper', ...)`) isn't
 *    resolved — pass a closure / `fn`.
 *  - array_filter does NOT preserve original keys for a sparse result (it
 *    reindexes); use after-the-fact array_values semantics only.
 */

/**
 * Sum a numeric list. Lives in the PRELUDE (not stdlib .o) so call-site
 * element inference / monomorphization types `$a` concretely: over int[] the
 * accumulator stays an i64, over float[] the foreach value is a native double
 * and the loop-carried `$sum` WIDENS int→float (InferTypes::loopMerge) — the
 * addition is INLINE (no closure), so a float sum never round-trips through a
 * cell box (which would truncate the mantissa). A `0` seed keeps an all-int sum
 * integral; PHP promotes to float on the first float element.
 * An int sum that overflows goes on in float from that element, as php's `+`
 * does (the checked int `+` throws ArithmeticError here: caught, the result is
 * `(float)` of the sum so far plus the rest; the catch keeps the declared
 * `int|float`, so no caller reads a float through an int).
 *
 * @param int[]|float[] $a
 */
function array_sum(array $a): int|float
{
    $sum = 0;
    $i = 0;
    try {
        foreach ($a as $v) { $sum = $sum + $v; $i++; }
    } catch (\ArithmeticError) {
        $f = (float)$sum;
        $j = 0;
        foreach ($a as $v) {
            if ($j >= $i) { $f = $f + $v; }
            $j++;
        }
        return $f;
    }
    return $sum;
}

function array_product(array $a): int|float
{
    $p = 1;
    $i = 0;
    try {
        foreach ($a as $v) { $p = $p * $v; $i++; }
    } catch (\ArithmeticError) {
        $f = (float)$p;
        $j = 0;
        foreach ($a as $v) {
            if ($j >= $i) { $f = $f * $v; }
            $j++;
        }
        return $f;
    }
    return $p;
}

/**
 * `array_flip(a)` — swap keys and values. PRELUDE so call-site inference types
 * `$a` concretely (the values become keys, so they must carry a real int/string
 * type — an erased stdlib `array` would store them raw and misbox the new keys).
 */
function array_flip(array $a): array
{
    $out = [];
    foreach ($a as $k => $v) { $out[$v] = $k; }
    return $out;
}

/**
 * `str_split(s [, length])` — split `$s` into chunks of `$length` bytes (1 by
 * default). PRELUDE (like explode): each chunk is a `substr`, so the return
 * narrows to vec[string] compiled with the program; an erased stdlib `array`
 * return would box-tag each chunk into a vec[cell].
 */
function str_split(string $s, int $length = 1): array
{
    if ($length < 1) { throw new \ValueError('str_split(): Argument #2 ($length) must be greater than 0'); }
    $out = [];
    $n = \strlen($s);
    if ($n === 0) { return $out; }
    $i = 0;
    if ($length === 1) {
        // an index read answers a cached one-byte string; substr() allocates
        while ($i < $n) { $out[] = $s[$i]; $i = $i + 1; }
        return $out;
    }
    while ($i < $n) {
        $out[] = \substr($s, $i, $length);
        $i = $i + $length;
    }
    return $out;
}

function array_reduce(array $a, callable $callback, mixed $initial = null): mixed
{
    $carry = $initial;
    foreach ($a as $v) {
        $carry = $callback($carry, $v);
    }
    return $carry;
}

/**
 * `array_map(cb, arr)` — map each value, KEYS PRESERVED (a null callback is a
 * plain copy).
 *
 * ⛔ php's ZIP form (`array_map($cb, $a, $b)`) is NOT here. It needs a
 * variadic `array ...$more`, and array_map is compiled INTO THE COMPILER (src/
 * calls it), where adding the pack destabilised generation 2: `array_map` over
 * an ENUM array started SIGSEGVing and an unrelated assoc case began reading
 * raw cell bits. The zip form belongs in array_fns_ext.php under its own name,
 * or behind a variadic pack that Monomorphize handles for a callee the compiler
 * itself uses — see the epic memory before retrying.
 */
function array_map(?callable $cb, array $arr): array
{
    $out = [];
    if ($cb === null) {
        foreach ($arr as $k => $v) { $out[$k] = $v; }
        return $out;
    }
    foreach ($arr as $k => $v) {
        $out[$k] = $cb($v);
    }
    return $out;
}

/**
 * php's multi-array `array_map($cb, $a, $b, ...)` (LowerExprs rewrites the call): the
 * callback gets one value per array, shorter arrays pad with null, the result is a
 * list; a null callback zips into tuples.
 * @param mixed[] $arrays
 */
function __mc_array_map_zip(?callable $cb, array $arrays): array
{
    $cols = [];
    $n = 0;
    foreach ($arrays as $a) {
        $v = array_values($a);
        $cols[] = $v;
        if (count($v) > $n) { $n = count($v); }
    }
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $row = [];
        foreach ($cols as $c) { $row[] = $c[$i] ?? null; }
        $out[] = $cb === null ? $row : $cb(...$row);
    }
    return $out;
}

/**
 * `array_filter(arr, cb, mode)` — `$mode` selects what the callback receives:
 * ARRAY_FILTER_USE_KEY (2) the key alone, ARRAY_FILTER_USE_BOTH (1) value then
 * key, 0 (default) the value alone. Keys are preserved either way.
 */
function array_filter(array $arr, ?callable $cb = null, int $mode = 0): array
{
    if ($mode < 0 || $mode > 2) {
        throw new \ValueError('array_filter(): Argument #3 ($mode) must be one of ARRAY_FILTER_USE_VALUE, ARRAY_FILTER_USE_KEY, or ARRAY_FILTER_USE_BOTH');
    }
    $out = [];
    foreach ($arr as $k => $v) {
        if ($cb === null) {
            $keep = (bool)$v;
        } elseif ($mode === 2) {
            $keep = (bool)$cb($k);
        } elseif ($mode === 1) {
            $keep = (bool)$cb($v, $k);
        } else {
            $keep = (bool)$cb($v);
        }
        if ($keep) { $out[$k] = $v; }
    }
    return $out;
}

/** `usort($a, 'strcmp')` / `'strcasecmp'`: the fold flag (0 / 8) for `__mc_sort_strs_raw`, -1 for any other comparator. */
function __mc_usort_strfold(mixed $cmp): int
{
    if (!\is_string($cmp)) { return -1; }
    if ($cmp === 'strcmp') { return 0; }
    return $cmp === 'strcasecmp' ? 8 : -1;
}

/**
 * Bottom-up merge sort — O(n log n), STABLE (matches PHP 8+), and MOVE-BASED so
 * it is refcount-safe for string elements. A `$t`-temp 3-way swap (quicksort/
 * heapsort-with-swap) leaves `$t` dangling once the source slot is overwritten
 * on an rc'd string (int elements are inline, so a swap only corrupted strings);
 * merge only ever COPIES a value from a source slot into a destination slot
 * (`$dst[$k] = $src[$j]`), exactly the rc pattern the element store already
 * handles. A single typed aux buffer (`$tmp`, a vec[T] — no array_values
 * re-boxing to vec[cell]); successive passes ping-pong arr<->tmp and a final
 * copy-back lands the result in `$arr` when an odd number of passes ran. Faster
 * than the prior heapsort (sequential access, ~half the comparisons). Inlined
 * per function — only the comparison direction / callback differs.
 *
 * `mixed[]` is the CANONICAL element type, matching uasort/uksort. A prelude fn
 * is emitted linkonce_odr into every module and coalesced to ONE copy, so its
 * body may not be inferred from the call sites one module happens to see —
 * that gave sort() a vec[string] body (rc) in one object and a vec[int] one
 * (arena) in another, under a single symbol. Declaring the erased type here
 * makes every module compile the SAME body; a concrete caller still gets a fast
 * vec[T] copy from Monomorphize, under its own `$mono$` symbol.
 * @param mixed[] $arr
 */
function usort(array &$arr, callable $cmp): bool
{
    // php renumbers the VALUES of a sparse or string-keyed array, and the
    // merge below walks 0..n-1 (php-cs-fixer sorts `$cases[$index]`). A
    // codegen builtin — never `$arr = …` here, which changed how the body
    // co-owns its elements.
    \__mc_array_reindex($arr);
    $n = count($arr);
    if ($n < 2) { return true; }
    // `usort($a, 'strcmp')`: a list of strings sorted by byte order without a call per comparison
    $fold = \__mc_usort_strfold($cmp);
    if ($fold >= 0 && \__mc_sort_strs_raw($arr, $fold, 0)) { return true; }
    $tmp = [];
    for ($i = 0; $i < $n; $i = $i + 1) { $tmp[] = $arr[$i]; }
    $width = 1;
    $inArr = true;
    while ($width < $n) {
        $i = 0;
        while ($i < $n) {
            $mid = $i + $width; if ($mid > $n) { $mid = $n; }
            $hi = $i + 2 * $width; if ($hi > $n) { $hi = $n; }
            $l = $i; $r = $mid; $k = $i;
            if ($inArr) {
                while ($l < $mid && $r < $hi) { if ((int)$cmp($arr[$l], $arr[$r]) <= 0) { $tmp[$k] = $arr[$l]; $l = $l + 1; } else { $tmp[$k] = $arr[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $tmp[$k] = $arr[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $tmp[$k] = $arr[$r]; $r = $r + 1; $k = $k + 1; }
            } else {
                while ($l < $mid && $r < $hi) { if ((int)$cmp($tmp[$l], $tmp[$r]) <= 0) { $arr[$k] = $tmp[$l]; $l = $l + 1; } else { $arr[$k] = $tmp[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $arr[$k] = $tmp[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $arr[$k] = $tmp[$r]; $r = $r + 1; $k = $k + 1; }
            }
            $i = $i + 2 * $width;
        }
        $width = $width * 2;
        $inArr = !$inArr;
    }
    if (!$inArr) { for ($i = 0; $i < $n; $i = $i + 1) { $arr[$i] = $tmp[$i]; } }
    return true;
}

/**
 * Canonical `mixed[]` element — see the note on usort: a linkonce_odr prelude
 * body must not be specialised from the call sites of one module.
 * @param mixed[] $arr
 */
/**
 * Compare two values under one `SORT_*` flag. `SORT_FLAG_CASE` (8) is an
 * OR-able modifier on the STRING and NATURAL bases, so it is masked off first.
 *
 * Only the FLAGGED sort paths call this. The default `SORT_REGULAR` sorts keep
 * their inlined `<=>` / strcmp comparison — they are what the compiler's own
 * build uses, and a call per comparison would show up in build time.
 */
function __mc_sort_cmp(mixed $a, mixed $b, int $flags): int
{
    $ci = ($flags & 8) !== 0;
    $base = $flags & ~8;
    if ($base === 1) {
        $fa = (float)$a;
        $fb = (float)$b;
        if ($fa < $fb) { return -1; }
        if ($fa > $fb) { return 1; }
        return 0;
    }
    if ($base === 2 || $base === 5) {
        $sa = (string)$a;
        $sb = (string)$b;
        $r = $ci ? \strcasecmp($sa, $sb) : \strcmp($sa, $sb);
        if ($r < 0) { return -1; }
        if ($r > 0) { return 1; }
        return 0;
    }
    if ($base === 6) {
        $sa = (string)$a;
        $sb = (string)$b;
        $r = $ci ? \strnatcasecmp($sa, $sb) : \strnatcmp($sa, $sb);
        if ($r < 0) { return -1; }
        if ($r > 0) { return 1; }
        return 0;
    }
    return $a <=> $b;
}

function sort(array &$arr, int $flags = 0): bool
{
    if (\__mc_array_has_refs($arr)) {
        // Sort the keys, then move the reference slots in the new order.
        // Reading the values into a merge buffer would detach their aliases.
        $keys = \array_keys($arr);
        usort($keys, fn ($left, $right) => __mc_sort_cmp($arr[$left], $arr[$right], $flags));
        /** @var mixed[] $sorted */
        $sorted = [];
        foreach ($keys as $key) {
            $sorted[] =& $arr[$key];
        }
        $arr = $sorted;
        return true;
    }

    // php renumbers the VALUES of a sparse or string-keyed array, and the
    // merge below walks 0..n-1 (php-cs-fixer sorts `$cases[$index]`). A
    // codegen builtin — never `$arr = …` here, which changed how the body
    // co-owns its elements.
    \__mc_array_reindex($arr);
    // A non-default flag routes through usort — decorate-free, and it reuses
    // the same proven merge sort instead of duplicating six flagged bodies.
    if ($flags !== 0) {
        if (($flags & ~8) === 2 || ($flags & ~8) === 5) {
            if (\__mc_sort_strs_raw($arr, $flags & 8, 0)) { return true; }
        }
        return usort($arr, fn(mixed $x, mixed $y): int => __mc_sort_cmp($x, $y, $flags));
    }
    $n = count($arr);
    if ($n < 2) { return true; }
    if (\__mc_sort_native($arr)) { return true; }
    $tmp = [];
    for ($i = 0; $i < $n; $i = $i + 1) { $tmp[] = $arr[$i]; }
    $width = 1;
    $inArr = true;
    while ($width < $n) {
        $i = 0;
        while ($i < $n) {
            $mid = $i + $width; if ($mid > $n) { $mid = $n; }
            $hi = $i + 2 * $width; if ($hi > $n) { $hi = $n; }
            $l = $i; $r = $mid; $k = $i;
            if ($inArr) {
                while ($l < $mid && $r < $hi) { if ($arr[$l] <= $arr[$r]) { $tmp[$k] = $arr[$l]; $l = $l + 1; } else { $tmp[$k] = $arr[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $tmp[$k] = $arr[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $tmp[$k] = $arr[$r]; $r = $r + 1; $k = $k + 1; }
            } else {
                while ($l < $mid && $r < $hi) { if ($tmp[$l] <= $tmp[$r]) { $arr[$k] = $tmp[$l]; $l = $l + 1; } else { $arr[$k] = $tmp[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $arr[$k] = $tmp[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $arr[$k] = $tmp[$r]; $r = $r + 1; $k = $k + 1; }
            }
            $i = $i + 2 * $width;
        }
        $width = $width * 2;
        $inArr = !$inArr;
    }
    if (!$inArr) { for ($i = 0; $i < $n; $i = $i + 1) { $arr[$i] = $tmp[$i]; } }
    return true;
}

/**
 * Canonical `mixed[]` element — see the note on usort.
 * @param mixed[] $arr
 */
function rsort(array &$arr, int $flags = 0): bool
{
    // php renumbers the VALUES of a sparse or string-keyed array, and the
    // merge below walks 0..n-1 (php-cs-fixer sorts `$cases[$index]`). A
    // codegen builtin — never `$arr = …` here, which changed how the body
    // co-owns its elements.
    \__mc_array_reindex($arr);
    if ($flags !== 0) {
        if (($flags & ~8) === 2 || ($flags & ~8) === 5) {
            if (\__mc_sort_strs_raw($arr, $flags & 8, 1)) { return true; }
        }
        return usort($arr, fn(mixed $x, mixed $y): int => __mc_sort_cmp($y, $x, $flags));
    }
    $n = count($arr);
    if ($n < 2) { return true; }
    $tmp = [];
    for ($i = 0; $i < $n; $i = $i + 1) { $tmp[] = $arr[$i]; }
    $width = 1;
    $inArr = true;
    while ($width < $n) {
        $i = 0;
        while ($i < $n) {
            $mid = $i + $width; if ($mid > $n) { $mid = $n; }
            $hi = $i + 2 * $width; if ($hi > $n) { $hi = $n; }
            $l = $i; $r = $mid; $k = $i;
            if ($inArr) {
                while ($l < $mid && $r < $hi) { if ($arr[$l] >= $arr[$r]) { $tmp[$k] = $arr[$l]; $l = $l + 1; } else { $tmp[$k] = $arr[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $tmp[$k] = $arr[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $tmp[$k] = $arr[$r]; $r = $r + 1; $k = $k + 1; }
            } else {
                while ($l < $mid && $r < $hi) { if ($tmp[$l] >= $tmp[$r]) { $arr[$k] = $tmp[$l]; $l = $l + 1; } else { $arr[$k] = $tmp[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $arr[$k] = $tmp[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $arr[$k] = $tmp[$r]; $r = $r + 1; $k = $k + 1; }
            }
            $i = $i + 2 * $width;
        }
        $width = $width * 2;
        $inArr = !$inArr;
    }
    if (!$inArr) { for ($i = 0; $i < $n; $i = $i + 1) { $arr[$i] = $tmp[$i]; } }
    return true;
}

/**
 * `ksort` / `krsort` — sort by KEY (ascending / descending), preserving the
 * key=>value association. Self-contained bottom-up STABLE merge over the KEY
 * vector (the usort idiom — the old insertion sort was O(n²), a quadratic wall
 * on any real map); `array_keys` returns NaN-boxed cell keys, so the compare
 * dispatches by tag (string→strcmp, int→numeric) via __manticore_tagged_compare
 * — correct for both string and int keys. Does NOT call the shared sort() (that
 * would add a conflicting call site and erase sort's element type).
 */
function ksort(array &$arr, int $flags = 0): bool
{
    if ($flags !== 0) {
        return uksort($arr, fn(mixed $x, mixed $y): int => __mc_sort_cmp($x, $y, $flags));
    }
    if (\__mc_sort_assoc($arr, 0, 0)) { return true; }
    $keys = array_keys($arr);
    $n = count($keys);
    if ($n < 2) { return true; }
    $tmp = [];
    for ($i = 0; $i < $n; $i = $i + 1) { $tmp[] = $keys[$i]; }
    $width = 1;
    $inArr = true;
    while ($width < $n) {
        $i = 0;
        while ($i < $n) {
            $mid = $i + $width; if ($mid > $n) { $mid = $n; }
            $hi = $i + 2 * $width; if ($hi > $n) { $hi = $n; }
            $l = $i; $r = $mid; $k = $i;
            if ($inArr) {
                while ($l < $mid && $r < $hi) { if ($keys[$l] <= $keys[$r]) { $tmp[$k] = $keys[$l]; $l = $l + 1; } else { $tmp[$k] = $keys[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $tmp[$k] = $keys[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $tmp[$k] = $keys[$r]; $r = $r + 1; $k = $k + 1; }
            } else {
                while ($l < $mid && $r < $hi) { if ($tmp[$l] <= $tmp[$r]) { $keys[$k] = $tmp[$l]; $l = $l + 1; } else { $keys[$k] = $tmp[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $keys[$k] = $tmp[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $keys[$k] = $tmp[$r]; $r = $r + 1; $k = $k + 1; }
            }
            $i = $i + 2 * $width;
        }
        $width = $width * 2;
        $inArr = !$inArr;
    }
    if (!$inArr) { for ($i = 0; $i < $n; $i = $i + 1) { $keys[$i] = $tmp[$i]; } }
    $new = [];
    foreach ($keys as $k2) { $new[$k2] = $arr[$k2]; }
    $arr = $new;
    return true;
}

function krsort(array &$arr, int $flags = 0): bool
{
    if ($flags !== 0) {
        return uksort($arr, fn(mixed $x, mixed $y): int => __mc_sort_cmp($y, $x, $flags));
    }
    if (\__mc_sort_assoc($arr, 0, 1)) { return true; }
    $keys = array_keys($arr);
    $n = count($keys);
    if ($n < 2) { return true; }
    $tmp = [];
    for ($i = 0; $i < $n; $i = $i + 1) { $tmp[] = $keys[$i]; }
    $width = 1;
    $inArr = true;
    while ($width < $n) {
        $i = 0;
        while ($i < $n) {
            $mid = $i + $width; if ($mid > $n) { $mid = $n; }
            $hi = $i + 2 * $width; if ($hi > $n) { $hi = $n; }
            $l = $i; $r = $mid; $k = $i;
            if ($inArr) {
                while ($l < $mid && $r < $hi) { if ($keys[$l] >= $keys[$r]) { $tmp[$k] = $keys[$l]; $l = $l + 1; } else { $tmp[$k] = $keys[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $tmp[$k] = $keys[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $tmp[$k] = $keys[$r]; $r = $r + 1; $k = $k + 1; }
            } else {
                while ($l < $mid && $r < $hi) { if ($tmp[$l] >= $tmp[$r]) { $keys[$k] = $tmp[$l]; $l = $l + 1; } else { $keys[$k] = $tmp[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $keys[$k] = $tmp[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $keys[$k] = $tmp[$r]; $r = $r + 1; $k = $k + 1; }
            }
            $i = $i + 2 * $width;
        }
        $width = $width * 2;
        $inArr = !$inArr;
    }
    if (!$inArr) { for ($i = 0; $i < $n; $i = $i + 1) { $keys[$i] = $tmp[$i]; } }
    $new = [];
    foreach ($keys as $k2) { $new[$k2] = $arr[$k2]; }
    $arr = $new;
    return true;
}

/**
 * `asort` / `arsort` — sort by VALUE (ascending / descending), preserving the
 * key=>value association. Bottom-up STABLE merge (PHP 8 sorts are stable) over
 * two lockstep vectors — the keys and a pre-read values DECORATION, so each
 * comparison is one vector read (tagged compare), never a by-key map lookup.
 * The old insertion sort was O(n²) with a hashed `$arr[$keys[$j]]` read per
 * comparison — quadratic wall on any real map.
 */
function asort(array &$arr, int $flags = 0): bool
{
    if ($flags !== 0) {
        return uasort($arr, fn(mixed $x, mixed $y): int => __mc_sort_cmp($x, $y, $flags));
    }
    if (\__mc_sort_assoc($arr, 1, 0)) { return true; }
    $keys = array_keys($arr);
    $n = count($keys);
    if ($n < 2) { return true; }
    $vals = [];
    $ktmp = [];
    $vtmp = [];
    for ($i = 0; $i < $n; $i = $i + 1) { $vals[] = $arr[$keys[$i]]; $ktmp[] = $keys[$i]; $vtmp[] = $vals[$i]; }
    $width = 1;
    $inArr = true;
    while ($width < $n) {
        $i = 0;
        while ($i < $n) {
            $mid = $i + $width; if ($mid > $n) { $mid = $n; }
            $hi = $i + 2 * $width; if ($hi > $n) { $hi = $n; }
            $l = $i; $r = $mid; $k = $i;
            if ($inArr) {
                while ($l < $mid && $r < $hi) { if ($vals[$l] <= $vals[$r]) { $ktmp[$k] = $keys[$l]; $vtmp[$k] = $vals[$l]; $l = $l + 1; } else { $ktmp[$k] = $keys[$r]; $vtmp[$k] = $vals[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $ktmp[$k] = $keys[$l]; $vtmp[$k] = $vals[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $ktmp[$k] = $keys[$r]; $vtmp[$k] = $vals[$r]; $r = $r + 1; $k = $k + 1; }
            } else {
                while ($l < $mid && $r < $hi) { if ($vtmp[$l] <= $vtmp[$r]) { $keys[$k] = $ktmp[$l]; $vals[$k] = $vtmp[$l]; $l = $l + 1; } else { $keys[$k] = $ktmp[$r]; $vals[$k] = $vtmp[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $keys[$k] = $ktmp[$l]; $vals[$k] = $vtmp[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $keys[$k] = $ktmp[$r]; $vals[$k] = $vtmp[$r]; $r = $r + 1; $k = $k + 1; }
            }
            $i = $i + 2 * $width;
        }
        $width = $width * 2;
        $inArr = !$inArr;
    }
    if (!$inArr) { for ($i = 0; $i < $n; $i = $i + 1) { $keys[$i] = $ktmp[$i]; } }
    $new = [];
    foreach ($keys as $k2) { $new[$k2] = $arr[$k2]; }
    $arr = $new;
    return true;
}

function arsort(array &$arr, int $flags = 0): bool
{
    if ($flags !== 0) {
        return uasort($arr, fn(mixed $x, mixed $y): int => __mc_sort_cmp($y, $x, $flags));
    }
    if (\__mc_sort_assoc($arr, 1, 1)) { return true; }
    $keys = array_keys($arr);
    $n = count($keys);
    if ($n < 2) { return true; }
    $vals = [];
    $ktmp = [];
    $vtmp = [];
    for ($i = 0; $i < $n; $i = $i + 1) { $vals[] = $arr[$keys[$i]]; $ktmp[] = $keys[$i]; $vtmp[] = $vals[$i]; }
    $width = 1;
    $inArr = true;
    while ($width < $n) {
        $i = 0;
        while ($i < $n) {
            $mid = $i + $width; if ($mid > $n) { $mid = $n; }
            $hi = $i + 2 * $width; if ($hi > $n) { $hi = $n; }
            $l = $i; $r = $mid; $k = $i;
            if ($inArr) {
                while ($l < $mid && $r < $hi) { if ($vals[$l] >= $vals[$r]) { $ktmp[$k] = $keys[$l]; $vtmp[$k] = $vals[$l]; $l = $l + 1; } else { $ktmp[$k] = $keys[$r]; $vtmp[$k] = $vals[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $ktmp[$k] = $keys[$l]; $vtmp[$k] = $vals[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $ktmp[$k] = $keys[$r]; $vtmp[$k] = $vals[$r]; $r = $r + 1; $k = $k + 1; }
            } else {
                while ($l < $mid && $r < $hi) { if ($vtmp[$l] >= $vtmp[$r]) { $keys[$k] = $ktmp[$l]; $vals[$k] = $vtmp[$l]; $l = $l + 1; } else { $keys[$k] = $ktmp[$r]; $vals[$k] = $vtmp[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $keys[$k] = $ktmp[$l]; $vals[$k] = $vtmp[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $keys[$k] = $ktmp[$r]; $vals[$k] = $vtmp[$r]; $r = $r + 1; $k = $k + 1; }
            }
            $i = $i + 2 * $width;
        }
        $width = $width * 2;
        $inArr = !$inArr;
    }
    if (!$inArr) { for ($i = 0; $i < $n; $i = $i + 1) { $keys[$i] = $ktmp[$i]; } }
    $new = [];
    foreach ($keys as $k2) { $new[$k2] = $arr[$k2]; }
    $arr = $new;
    return true;
}

/**
 * `array_merge(...$arrays)`. PRELUDE, not the stdlib .o, for the reason spelled
 * out at the top of Runtime/Stdlib/Arrays.php: an extern's `array` param erases
 * its element, so a re-stored value reads back with the WRONG repr. As an extern
 * this returned an array of RAW object pointers under a CELL-repr result, and
 * every `instanceof` over the merged elements answered false — symfony's
 * `Table::render()` merges `$this->headers + [$divider] + $this->rows` and then
 * asks `$row instanceof TableSeparator`, so the separator sorted as a data row
 * and `getNumberOfColumns()` walked off the buffer. The identical body compiles
 * correctly in-module, where call-site element inference types the parameter.
 * Being variadic it could not live in the stdlib .o anyway (same rule as `pack`).
 */
function array_merge(array ...$arrays): array
{
    // Lists of one element kind concatenate by memcpy.
    $out = [];
    if (\__mc_fast_cat($arrays)) { \__mc_list_cat_into($out, $arrays); return $out; }
    foreach ($arrays as $arr) {
        // nothing to renumber in the first one: the result starts as it, copied on the first write
        if ($out === [] && \__mc_str_keys_into($out, $arr)) { continue; }
        foreach ($arr as $k => $v) {
            if (\is_int($k)) {
                $out[] = $v;
            } else {
                $out[$k] = $v;
            }
        }
    }
    return $out;
}

/**
 * `array_reverse(arr)` — values in reverse order, reindexed. In the PRELUDE so
 * call-site element inference / monomorphization types `$a` CONCRETELY (vec[int]
 * etc.) — array_values then re-boxes each typed element to a tagged cell. A
 * `mixed[]` docblock would instead type `$a` a vec[CELL], which the call site
 * does not element-box (it passes the raw vec[int]) → the elements stay raw and
 * canonical NaN-boxing misreads them as doubles. So leave `$a` a bare `array`.
 */
function array_reverse(array $a, bool $preserve_keys = false): array
{
    // php: STRING keys are ALWAYS kept; INT keys are re-indexed unless
    // $preserve_keys. The old body used array_values and dropped every key.
    $out = [];
    if (!$preserve_keys && \__mc_fast_list($a)) { \__mc_list_range_into($out, $a, 0, \count($a), true); return $out; }
    $keys = \array_keys($a);
    $i = \count($keys) - 1;
    while ($i >= 0) {
        $k = $keys[$i];
        if ($preserve_keys || \is_string($k)) { $out[$k] = $a[$k]; }
        else { $out[] = $a[$k]; }
        $i = $i - 1;
    }
    return $out;
}

/**
 * `array_slice($arr, $offset, $length, $preserve_keys)`. PRELUDE (see
 * array_reverse): bare-`array` param so call-site element inference types the
 * element and the copied values ride it (a stdlib extern would erase → NaN-box
 * misreads a raw int as a double). PHP semantics: STRING keys always kept, INT
 * keys reindexed from 0 unless `$preserve_keys`.
 */
function array_slice(array $arr, int $offset, ?int $length = null, bool $preserve_keys = false): array
{
    $count = count($arr);
    if ($offset < 0) { $offset = max(0, $count + $offset); }
    if ($length === null) {
        $end = $count;
    } elseif ($length < 0) {
        $end = max($offset, $count + $length);
    } else {
        $end = min($count, $offset + $length);
    }
    $out = [];
    if (\__mc_fast_list($arr) && (!$preserve_keys || $offset === 0)) {
        $to = (int)$end;
        if ($to > $offset) { \__mc_list_range_into($out, $arr, $offset, $to, false); }
        return $out;
    }
    $i = 0;
    foreach ($arr as $k => $v) {
        if ($i >= $end) { break; }
        if ($i >= $offset) {
            if (is_string($k)) { $out[$k] = $v; }
            elseif ($preserve_keys) { $out[$k] = $v; }
            else { $out[] = $v; }
        }
        $i = $i + 1;
    }
    return $out;
}

/**
 * `array_pad(arr, size, value)` — pad to abs(size) with `value` (right when
 * size > 0, left when size < 0); a shorter `size` returns the input values.
 * PRELUDE (see array_reverse) so call-site element inference types `$arr`
 * concretely — leave it a bare `array` (a `mixed[]` docblock → vec[cell] →
 * unboxed raw elements at the call boundary).
 *
 * @param mixed $value
 */
function array_pad(array $arr, int $size, mixed $value): array
{
    $vals = array_values($arr);
    $n = count($vals);
    $want = $size < 0 ? -$size : $size;
    if ($want <= $n) { return $vals; }
    $pad = $want - $n;
    $out = [];
    if ($size < 0) {
        for ($i = 0; $i < $pad; $i = $i + 1) { $out[] = $value; }
        foreach ($vals as $v) { $out[] = $v; }
    } else {
        foreach ($vals as $v) { $out[] = $v; }
        for ($i = 0; $i < $pad; $i = $i + 1) { $out[] = $value; }
    }
    return $out;
}

/**
 * `explode(separator, string [, limit])`. PRELUDE, not the stdlib .o: compiled WITH
 * the user program its return narrows to `vec[string]` (every `$out[]` is a
 * `substr`); the standalone-.o build erased the bare-`array` return and box-
 * tagged each segment into a `vec[cell]` (~0.7x php — the boxing, NOT the loop,
 * was the cost). `$h = (int)$hit` unboxes the `int|false` cell once so the two
 * position computations are raw int math, not tagged-cell arithmetic. The
 * compiler itself calls explode (lexer/parser), so the Zend cold-seed must inject
 * this too — find_prelude_src reads via \file_get_contents + MANTICORE_PRELUDE.
 */
function explode(string $separator, string $string, int $limit = PHP_INT_MAX): array
{
    if ($separator === '') { return [$string]; }
    if ($limit === 0) { $limit = 1; }
    $dLen = \strlen($separator);
    $subLen = \strlen($string);
    $out = [];
    $pos = 0;
    while ($limit > 1) {
        $hit = \strpos($string, $separator, $pos);
        if ($hit === false) { break; }
        $h = (int)$hit;
        $out[] = \substr($string, $pos, $h - $pos);
        $pos = $h + $dLen;
        $limit = $limit - 1;
    }
    $out[] = \substr($string, $pos, $subLen - $pos);
    return $out;
}

/**
 * `array_combine(keys, values)` — a new array pairing each key with the value at
 * the same position. Both are re-listed into typed in-module vecs first so the
 * result's keys/values carry real types (an erased stdlib return would misbox).
 */
function array_combine(array $keys, array $values): array
{
    if (\count($keys) !== \count($values)) {
        throw new \ValueError('array_combine(): Argument #1 ($keys) and argument #2 ($values) must have the same number of elements');
    }
    $ks = [];
    foreach ($keys as $k) { $ks[] = $k; }
    $out = [];
    $i = 0;
    foreach ($values as $v) {
        $out[$ks[$i]] = $v;
        $i = $i + 1;
    }
    return $out;
}

/**
 * `array_fill_keys(keys, value)` — every key mapped to the same value.
 */
function array_fill_keys(array $keys, mixed $value): array
{
    $out = [];
    foreach ($keys as $k) { $out[$k] = $value; }
    return $out;
}

/**
 * `array_diff(arr, ...others)` — elements of `$arr` whose (string) value is in
 * none of the other arrays, keys preserved (PHP compares values as strings).
 * One hash set over the others: O(n + m), not O(n * m).
 */
function array_diff(array $arr, array ...$others): array
{
    /** @var array<string,bool> $seen */
    $seen = [];
    foreach ($others as $o) {
        foreach ($o as $w) { $seen['s' . $w] = true; }
    }
    $out = [];
    foreach ($arr as $k => $v) {
        if (!isset($seen['s' . $v])) { $out[$k] = $v; }
    }
    return $out;
}

/**
 * `array_intersect(arr, ...others)` — elements of `$arr` whose (string) value is
 * present in EVERY other array, keys preserved. One hash table of how many
 * leading `$others` hold each value: O(n + m).
 */
function array_intersect(array $arr, array ...$others): array
{
    $need = count($others);
    /** @var array<string,int> $seen */
    $seen = [];
    foreach ($others as $oi => $o) {
        foreach ($o as $w) {
            $k = 's' . $w;
            if (($seen[$k] ?? 0) === $oi) { $seen[$k] = $oi + 1; }
        }
    }
    $out = [];
    foreach ($arr as $k => $v) {
        if (($seen['s' . $v] ?? 0) === $need) { $out[$k] = $v; }
    }
    return $out;
}

/**
 * `array_diff_key(arr, ...others)` — entries of `$arr` whose KEY appears in none
 * of the other arrays.
 */
function array_diff_key(array $arr, array ...$others): array
{
    $out = [];
    foreach ($arr as $k => $v) {
        $found = false;
        foreach ($others as $o) {
            if (array_key_exists($k, $o)) { $found = true; break; }
        }
        if (!$found) { $out[$k] = $v; }
    }
    return $out;
}

/**
 * `array_intersect_key(arr, ...others)` — entries of `$arr` whose KEY appears in
 * every other array.
 */
function array_intersect_key(array $arr, array ...$others): array
{
    $out = [];
    foreach ($arr as $k => $v) {
        $inAll = true;
        foreach ($others as $o) {
            if (!array_key_exists($k, $o)) { $inAll = false; break; }
        }
        if ($inAll) { $out[$k] = $v; }
    }
    return $out;
}

/**
 * `array_unique(arr, flags)` — first occurrence of each value, keys preserved.
 *
 * The default is SORT_STRING (2), NOT a loose `==`: php compares the values as
 * STRINGS, so `[0, "a", false]` keeps all three ("0" / "a" / "") while a loose
 * compare would drop `false` against `0`. SORT_REGULAR (0) is the loose compare
 * and SORT_NUMERIC (1) compares as floats.
 */
function array_unique(array $arr, int $flags = 2): array
{
    /** @var mixed[] $out */
    $out = [];
    if ($flags === 2) {
        // All ints / all strings: the value is its own set key (a canonical int string
        // becomes the int key, which is the same identity), no prefix concat per element.
        $allInt = true;
        $allStr = true;
        foreach ($arr as $v) {
            if (!\is_int($v)) { $allInt = false; }
            if (!\is_string($v)) { $allStr = false; }
            if (!$allInt && !$allStr) { break; }
        }
        if ($allInt) {
            /** @var array<int,bool> $seenInt */
            $seenInt = [];
            foreach ($arr as $k => $v) {
                if (isset($seenInt[$v])) { continue; }
                $seenInt[$v] = true;
                $out[$k] = $v;
            }
            return $out;
        }
        if ($allStr) {
            /** @var array<string,bool> $seenStr */
            $seenStr = [];
            foreach ($arr as $k => $v) {
                if (isset($seenStr[$v])) { continue; }
                $seenStr[$v] = true;
                $out[$k] = $v;
            }
            return $out;
        }
        // Linear: the string form of a value is its identity. The 's' prefix
        // keeps every key a string ("1" would otherwise become the int key 1).
        /** @var array<string,bool> $seen */
        $seen = [];
        foreach ($arr as $k => $v) {
            $key = 's' . (string)$v;
            if (isset($seen[$key])) { continue; }
            $seen[$key] = true;
            $out[$k] = $v;
        }
        return $out;
    }

    foreach ($arr as $k => $v) {
        $dup = false;
        foreach ($out as $w) {
            if ($flags === 0) {
                if ($w == $v) { $dup = true; break; }
            } elseif ($flags === 1) {
                if ((float)$w === (float)$v) { $dup = true; break; }
            } else {
                if ((string)$w === (string)$v) { $dup = true; break; }
            }
        }
        if (!$dup) { $out[$k] = $v; }
    }
    return $out;
}

/**
 * `array_count_values(arr)` — map each (int|string) value to how many times it
 * occurs.
 */
function array_count_values(array $arr): array
{
    $out = [];
    foreach ($arr as $v) {
        if (isset($out[$v])) { $out[$v] = $out[$v] + 1; }
        else { $out[$v] = 1; }
    }
    return $out;
}

/**
 * `array_chunk(arr, size, preserve_keys)` — split into sub-arrays of `$size`.
 */
function array_chunk(array $arr, int $size, bool $preserve_keys = false): array
{
    if ($size < 1) { $size = 1; }
    $out = [];
    $chunk = [];
    $i = 0;
    foreach ($arr as $k => $v) {
        if ($preserve_keys) { $chunk[$k] = $v; } else { $chunk[] = $v; }
        $i = $i + 1;
        if ($i === $size) { $out[] = $chunk; $chunk = []; $i = 0; }
    }
    if ($i > 0) { $out[] = $chunk; }
    return $out;
}

/**
 * `array_replace(arr, ...others)` — later arrays overwrite earlier entries by
 * key (a shallow, non-recursive merge that keeps string AND int keys).
 */
function array_replace(array $arr, array ...$others): array
{
    /** @var array<array-key, mixed> $out */
    $out = [];
    foreach ($arr as $k => $v) { $out[$k] = $v; }
    foreach ($others as $o) {
        foreach ($o as $k => $v) { $out[$k] = $v; }
    }
    return $out;
}

/**
 * `array_push(arr, ...values)` — append each value, returning the new count.
 */
function array_push(array &$arr, mixed ...$values): int
{
    foreach ($values as $v) { $arr[] = $v; }
    return \count($arr);
}

/**
 * `uasort(arr, cmp)` — sort by VALUE with a user comparison, keys preserved
 * (insertion sort, so stable). The values are materialised into a LOCAL typed
 * list via `foreach` first, then compared by int index — the same shape that
 * lets `usort` pass values into the callback. Reading `$arr[$dynamicKey]`
 * straight into the callback instead would hand it a raw (unboxed) value, since
 * an element read by a dynamic key off a bare-`array` param erases its type.
 * @param mixed[] $arr
 */
function uasort(array &$arr, callable $cmp): bool
{
    // Decorate-sort-undecorate over usort, preserving keys. Correct for every
    // comparator — `$a <=> $b`, `strcmp(...)`, value-extracting, AND bare integer
    // arithmetic (`fn($x, $y) => $x - $y`): the callable dimension monomorphizes
    // `$cmp`/`$arr`, and the decorated pair's boxed values de-cellify back to the
    // byref param's concrete representation at the `$arr = $new` writeback.
    $pairs = [];
    foreach ($arr as $k => $v) { $pairs[] = ["k" => $k, "v" => $v]; }
    usort($pairs, fn($a, $b) => $cmp($a["v"], $b["v"]));
    $new = [];
    foreach ($pairs as $p) { $new[$p["k"]] = $p["v"]; }
    $arr = $new;
    return true;
}

/**
 * `uksort(arr, cmp)` — sort by KEY with a user comparison, values kept with
 * their keys.
 * @param mixed[] $arr
 */
function uksort(array &$arr, callable $cmp): bool
{
    $keys = array_keys($arr);
    $n = count($keys);
    if ($n < 2) { return true; }
    $tmp = [];
    for ($i = 0; $i < $n; $i = $i + 1) { $tmp[] = $keys[$i]; }
    $width = 1;
    $inArr = true;
    while ($width < $n) {
        $i = 0;
        while ($i < $n) {
            $mid = $i + $width; if ($mid > $n) { $mid = $n; }
            $hi = $i + 2 * $width; if ($hi > $n) { $hi = $n; }
            $l = $i; $r = $mid; $k = $i;
            if ($inArr) {
                while ($l < $mid && $r < $hi) { if ((int)$cmp($keys[$l], $keys[$r]) <= 0) { $tmp[$k] = $keys[$l]; $l = $l + 1; } else { $tmp[$k] = $keys[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $tmp[$k] = $keys[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $tmp[$k] = $keys[$r]; $r = $r + 1; $k = $k + 1; }
            } else {
                while ($l < $mid && $r < $hi) { if ((int)$cmp($tmp[$l], $tmp[$r]) <= 0) { $keys[$k] = $tmp[$l]; $l = $l + 1; } else { $keys[$k] = $tmp[$r]; $r = $r + 1; } $k = $k + 1; }
                while ($l < $mid) { $keys[$k] = $tmp[$l]; $l = $l + 1; $k = $k + 1; }
                while ($r < $hi)  { $keys[$k] = $tmp[$r]; $r = $r + 1; $k = $k + 1; }
            }
            $i = $i + 2 * $width;
        }
        $width = $width * 2;
        $inArr = !$inArr;
    }
    if (!$inArr) { for ($i = 0; $i < $n; $i = $i + 1) { $keys[$i] = $tmp[$i]; } }
    $new = [];
    foreach ($keys as $k2) { $new[$k2] = $arr[$k2]; }
    $arr = $new;
    return true;
}

/**
 * `array_column(rows, column [, index])` — the values of one column of a list
 * of rows, optionally keyed by another column. PRELUDE: compiled with the
 * program, the rows keep their static type (a stdlib body needed a boxed copy of
 * the whole input per call). OBJECT rows work through `get_object_vars()` in a
 * branch of their own, so the common array-row path never meets a union row
 * type. A row without the column is skipped; a column holding null is kept.
 */
function array_column(array $array, int|string|null $column_key, int|string|null $index_key = null): array
{
    $out = [];
    foreach ($array as $rawRow) {
        if (!\is_array($rawRow)) {
            // php skips a row that is neither an array nor an object (a scalar has no columns), except
            // when the whole row is asked for.
            if (!\is_object($rawRow)) {
                if ($column_key === null) { $out[] = $rawRow; }
                continue;
            }
            $vars = \__mc_object_vars($rawRow);
            if ($column_key === null) {
                $oval = $vars;
            } else {
                $oval = $vars[$column_key] ?? null;
                if ($oval === null && !\array_key_exists($column_key, $vars)) { continue; }
            }
            if ($index_key !== null && isset($vars[$index_key])) {
                $out[$vars[$index_key]] = $oval;
            } else {
                $out[] = $oval;
            }
            continue;
        }
        if ($column_key === null) {
            $val = $rawRow;
        } else {
            $val = $rawRow[$column_key] ?? null;
            if ($val === null && !\array_key_exists($column_key, $rawRow)) { continue; }
        }
        if ($index_key !== null && isset($rawRow[$index_key])) {
            $out[$rawRow[$index_key]] = $val;
        } else {
            $out[] = $val;
        }
    }
    return $out;
}

/** get_object_vars() through an erased receiver: an enum case has no static property walk. */
function __mc_object_vars(mixed $o): array
{
    return \get_object_vars($o);
}
