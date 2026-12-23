<?php

/**
 * Pure-PHP implementations of common PHP string std functions on top
 * of libc primitives bound via #[Ffi\Library, Symbol] in
 * {@see Runtime\Libc}. No external runtime, no external libs.
 *
 * Naming: the symbols here live in the GLOBAL namespace (no `namespace`
 * declaration) so PHP code calling `str_starts_with($x, $y)` resolves
 * to these directly. The compiler's `tryCompileBuiltin` table is the
 * gate keeper — anything it does NOT handle inline falls through to
 * the user-function resolution path, which then finds these.
 *
 * Calls into `Runtime\Libc` use fully-qualified names because the
 * parser doesn't yet wire `use function` into a per-file alias table.
 */

function str_starts_with(string $haystack, string $needle): bool
{
    $nLen = \strlen($needle);
    if ($nLen === 0) {
        return true;
    }
    $hLen = \strlen($haystack);
    if ($nLen > $hLen) {
        return false;
    }
    return \Runtime\Libc\memcmp($haystack, $needle, $nLen) === 0;
}

function str_ends_with(string $haystack, string $needle): bool
{
    $nLen = \strlen($needle);
    if ($nLen === 0) {
        return true;
    }
    $hLen = \strlen($haystack);
    if ($nLen > $hLen) {
        return false;
    }
    // `substr` is a compiler-inline builtin — gives us a fresh
    // NUL-terminated tail without FFI pointer math.
    return \Runtime\Libc\memcmp(\substr($haystack, $hLen - $nLen), $needle, $nLen) === 0;
}

function str_contains(string $haystack, string $needle): bool
{
    $nLen = \strlen($needle);
    if ($nLen === 0) {
        return true;
    }
    // The `strpos` builtin (memchr + memcmp over the header lengths): the old
    // per-position substr-and-compare allocated a string at every offset.
    return \strpos($haystack, $needle) !== false;
}

/**
 * Like PHP's `trim`/`ltrim`/`rtrim`. Default mask is " \t\n\r\0\v"
 * — the historic PHP "whitespace + NUL" set.
 */
/** Internal: true iff byte $b appears in $mask. Linear scan. */
function __mask_has_byte(string $mask, int $b): bool
{
    $mLen = \strlen($mask);
    for ($j = 0; $j < $mLen; $j = $j + 1) {
        if (\ord($mask[$j]) === $b) { return true; }
    }
    return false;
}

/**
 * Internal (strspn / strcspn): the first offset in `[$from, $to)` of `$s` whose byte is (`$in` false) or is not
 * (`$in` true) in `$mask`, else `$to`. The mask is a 256-bit set in four words, built once per call; a one-byte
 * mask under strcspn is a `memchr`.
 */
function __mc_span(string $s, string $mask, int $from, int $to, bool $in): int
{
    if ($from >= $to) { return $from; }
    $p = \Runtime\Unsafe\addr($s);
    $mn = \strlen($mask);
    if ($mn === 1 && !$in) {
        $r = \Runtime\Unsafe\find_byte(\Runtime\Unsafe\offset($p, $from), $to - $from, \ord($mask));
        return $r < 0 ? $to : $from + $r;
    }
    $b0 = 0; $b1 = 0; $b2 = 0; $b3 = 0;
    if ($mn > 0) {
        $m = \Runtime\Unsafe\addr($mask);
        for ($j = 0; $j < $mn; $j++) {
            $o = \Runtime\Unsafe\load_u8($m, $j);
            $bit = 1 << ($o & 63);
            $w = $o >> 6;
            if ($w === 0) { $b0 = $b0 | $bit; }
            elseif ($w === 1) { $b1 = $b1 | $bit; }
            elseif ($w === 2) { $b2 = $b2 | $bit; }
            else { $b3 = $b3 | $bit; }
        }
    }
    $i = $from;
    while ($i < $to) {
        $o = \Runtime\Unsafe\load_u8($p, $i);
        $w = $o >> 6;
        $set = $w === 0 ? $b0 : ($w === 1 ? $b1 : ($w === 2 ? $b2 : $b3));
        if ((($set >> ($o & 63)) & 1) === 1 ? !$in : $in) { return $i; }
        $i++;
    }
    return $to;
}
/**
 * Internal: 256-byte membership table for a trim mask (also `ucwords` separators), php_charmask semantics
 * (`a..z` is a range when its end byte >= its start byte). The table of the last mask is kept; callers only read it.
 */
function __trim_table(string $mask): string
{
    static $last = '';
    static $tab = '';
    if ($tab !== '' && $mask === $last) { return $tab; }
    $t = \Runtime\Unsafe\str_alloc(256);
    $tp = \Runtime\Unsafe\addr($t);
    for ($k = 0; $k < 256; $k = $k + 8) { \Runtime\Unsafe\store_i64($tp, $k, 0); }
    $m = \strlen($mask);
    for ($k = 0; $k < $m; $k = $k + 1) {
        $c = \ord($mask[$k]);
        if ($k + 3 < $m && \ord($mask[$k + 1]) === 46 && \ord($mask[$k + 2]) === 46 && \ord($mask[$k + 3]) >= $c) {
            $e = \ord($mask[$k + 3]);
            for (; $c <= $e; $c = $c + 1) { \Runtime\Unsafe\store_u8($tp, $c, 1); }
            $k = $k + 3;
        } else {
            \Runtime\Unsafe\store_u8($tp, $c, 1);
        }
    }
    $last = $mask;
    $tab = $t;
    return $t;
}

/** Internal: trim `$s`; bit 1 of `$mode` strips the left, bit 2 the right. */
function __trim_impl(string $s, string $mask, int $mode): string
{
    $len = \strlen($s);
    $p = \Runtime\Unsafe\addr($s);
    $i = 0;
    $j = $len;
    if ($mask === " \f\n\r\t\x0B\0") {
        if (($mode & 1) !== 0) {
            while ($i < $j) {
                $c = \Runtime\Unsafe\load_u8($p, $i);
                if ($c !== 32 && $c !== 10 && $c !== 13 && $c !== 9 && $c !== 11 && $c !== 12 && $c !== 0) { break; }
                $i = $i + 1;
            }
        }
        if (($mode & 2) !== 0) {
            while ($j > $i) {
                $c = \Runtime\Unsafe\load_u8($p, $j - 1);
                if ($c !== 32 && $c !== 10 && $c !== 13 && $c !== 9 && $c !== 11 && $c !== 12 && $c !== 0) { break; }
                $j = $j - 1;
            }
        }
    } elseif (\strlen($mask) === 1) {
        // one byte (`ltrim($name, '\\')`, `rtrim($path, '/')`): no table
        $c0 = \ord($mask);
        if (($mode & 1) !== 0) {
            while ($i < $j && \Runtime\Unsafe\load_u8($p, $i) === $c0) { $i = $i + 1; }
        }
        if (($mode & 2) !== 0) {
            while ($j > $i && \Runtime\Unsafe\load_u8($p, $j - 1) === $c0) { $j = $j - 1; }
        }
    } else {
        $table = \__trim_table($mask);
        $t = \Runtime\Unsafe\addr($table);
        if (($mode & 1) !== 0) {
            while ($i < $j && \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i)) === 1) { $i = $i + 1; }
        }
        if (($mode & 2) !== 0) {
            while ($j > $i && \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $j - 1)) === 1) { $j = $j - 1; }
        }
    }
    if ($i === 0 && $j === $len) { return $s; }
    return \substr($s, $i, $j - $i);
}

function ltrim(string $string, string $characters = " \f\n\r\t\x0B\0"): string
{
    return __trim_impl($string, $characters, 1);
}

function rtrim(string $string, string $characters = " \f\n\r\t\x0B\0"): string
{
    return __trim_impl($string, $characters, 2);
}

function trim(string $string, string $characters = " \f\n\r\t\x0B\0"): string
{
    return __trim_impl($string, $characters, 3);
}

/**
 * `strrpos` — last occurrence of needle in haystack, or false.
 * Walks haystack right-to-left so single-character needles match
 * the cheap byte path; multi-character needles fall to memcmp.
 */
/**
 * Index of the last `$needle` occurrence in `$haystack`, or false when
 * not found — php.net semantics, matching strpos/stripos.
 */
function strrpos(string $haystack, string $needle, int $offset = 0): int|false
{
    if ($offset > \strlen($haystack) || $offset < -\strlen($haystack)) {
        throw new \ValueError('strrpos(): Argument #3 ($offset) must be contained in argument #1 ($haystack)');
    }
    $hLen = \strlen($haystack);
    $nLen = \strlen($needle);
    // PHP 8 allows an empty needle: it matches at the end of the haystack,
    // clamped by a negative offset (strrpos('abc', '', -1) === 2).
    if ($nLen === 0) {
        return $offset < 0 ? \max(0, $hLen + $offset) : $hLen;
    }
    if ($nLen > $hLen) { return false; }
    $start = $hLen - $nLen;
    $low = 0;
    if ($offset >= 0) {
        $low = $offset;
    } elseif (-$offset >= $nLen) {
        $start = $hLen + $offset;
    }
    $first = \ord($needle);
    for ($i = $start; $i >= $low; $i = $i - 1) {
        if (\ord($haystack[$i]) !== $first) { continue; }
        if ($nLen === 1 || \Runtime\Libc\memcmp(\substr($haystack, $i, $nLen), $needle, $nLen) === 0) {
            return $i;
        }
    }
    return false;
}

/**
 * Offset of the first `$needle` occurrence, or false when not found —
 * php.net semantics. Direct `strpos(...)` calls are served by the inline
 * builtin (EmitLlvmBuiltins), which already returns false; this body is the
 * symbol a callable-string path (`array_map('strpos', ...)`) resolves to, so
 * it must agree with the builtin rather than carry its own convention.
 */
function strpos(string $haystack, string $needle, int $offset = 0): int|false
{
    $hLen = \strlen($haystack);
    if ($offset > $hLen || $offset < -$hLen) {
        throw new \ValueError('strpos(): Argument #3 ($offset) must be contained in argument #1 ($haystack)');
    }
    if ($offset < 0) { $offset = $hLen + $offset; }
    $nLen = \strlen($needle);
    if ($nLen === 0) { return $offset; }
    $r = \Runtime\Unsafe\find(\Runtime\Unsafe\offset(\Runtime\Unsafe\addr($haystack), $offset), $hLen - $offset, \Runtime\Unsafe\addr($needle), $nLen);
    return $r < 0 ? false : $r + $offset;
}

/**
 * `str_replace` — PHP `array|string $search, array|string $replace`. An array
 * search applies each pair in order (a scalar `$replace` is used for every
 * search; an array `$replace` is positional, missing entries → ''). A scalar
 * search delegates to the single-pair worker. The union params are NaN-boxed
 * cells; `is_array` dispatches, and a scalar arm coerces the cell to string.
 *
 * `$count` receives the total number of replacements, summed over every pair and
 * counted against the subject as it stands when that pair runs — php counts the
 * same way, so `str_replace(['a','b'], 'b', 'a')` reports 2. It costs one extra
 * scan per pair: the native worker knows the number (it counts to size the
 * output) but does not hand it back, and widening that builtin's arity would
 * also move the FuseSplitJoin rewrite target, so the count is taken here.
 *
 * @param array|string $search
 * @param array|string $replace
 */
function str_replace(array|string $search, array|string $replace, array|string $subject,
                     #[\Manticore\Attr\RefOut] int &$count = 0): array|string
{
    if (!\is_array($subject)) { return \str_replace__str($search, $replace, $subject, $count); }
    $count = 0;
    $out = [];
    foreach ($subject as $k => $one) {
        $c = 0;
        $out[$k] = \str_replace__str($search, $replace, (string)$one, $c);
        $count = $count + $c;
    }
    return $out;
}

/**
 * One string subject — the typed overload a statically-string subject reaches.
 * An array search applies each pair in ITERATION order (keys are irrelevant);
 * an array replace is positional in the same order, a missing one is ''.
 *
 * @param array|string $search
 * @param array|string $replace
 */
#[\Manticore\Attr\Overload('str_replace')]
function str_replace__str(array|string $search, array|string $replace, string $subject,
                          #[\Manticore\Attr\RefOut] int &$count = 0): string
{
    $count = 0;
    if (is_array($search)) {
        $out = $subject;
        /** @var string[] $needles */
        $needles = [];
        foreach ($search as $sv) { $needles[] = (string)$sv; }
        $n = \count($needles);
        $repIsArr = is_array($replace);
        /** @var string[] $reps */
        $reps = [];
        if ($repIsArr) { foreach ($replace as $rv) { $reps[] = (string)$rv; } }
        $i = 0;
        while ($i < $n) {
            $rep = $repIsArr ? ($reps[$i] ?? '') : (string)$replace;
            $one = $needles[$i];
            $i = $i + 1;
            if ($one === '') { continue; }
            $d = \strlen($rep) - \strlen($one);
            $before = \strlen($out);
            // equal lengths leave no trace in the size: count first
            $hits = $d === 0 ? \substr_count($out, $one) : 0;
            $out = __mir_str_replace_one($one, $rep, $out);
            if ($d !== 0) { $hits = \intdiv(\strlen($out) - $before, $d); }
            $count = $count + $hits;
        }
        return $out;
    }
    return \str_replace__s3((string)$search, (string)$replace, $subject, $count);
}

/**
 * Single search/replace pair worker. Walks haystack left-to-right, appending
 * the next chunk from haystack and the replacement, until no more matches.
 * Linear in haystack length.
 */
function __mir_str_replace_one(string $search, string $replace, string $subject): string
{
    $n = \strlen($subject);
    $sLen = \strlen($search);
    if ($sLen === 0 || $sLen > $n) { return $subject; }
    $hits = \__mc_count_hits($subject, 0, $n, $search);
    return $hits === 0 ? $subject : \__mc_replace_hits($search, $replace, $subject, $hits);
}

/** All three strings: the typed body a statically-string call reaches (no cell parameters). */
#[\Manticore\Attr\Overload('str_replace')]
function str_replace__s3(string $search, string $replace, string $subject, #[\Manticore\Attr\RefOut] int &$count = 0): string
{
    $count = 0;
    $sLen = \strlen($search);
    if ($sLen === 0 || $sLen > \strlen($subject)) { return $subject; }
    // the replacement worker is an LLVM builtin (the PHP body natively); the count comes from the size change,
    // or from one count pass when the sizes are equal
    $d = \strlen($replace) - $sLen;
    if ($d === 0) {
        $count = \__mc_count_hits($subject, 0, \strlen($subject), $search);
        return $count === 0 ? $subject : \__mir_str_replace_one($search, $replace, $subject);
    }
    $out = \__mir_str_replace_one($search, $replace, $subject);
    $count = \intdiv(\strlen($out) - \strlen($subject), $d);
    return $out;
}

/** Non-overlapping matches of `$needle` (not empty) in `$haystack` bytes `[$from, $to)`. */
function __mc_count_hits(string $haystack, int $from, int $to, string $needle): int
{
    $p = \Runtime\Unsafe\addr($haystack);
    $q = \Runtime\Unsafe\addr($needle);
    $m = \strlen($needle);
    if ($m === 1) {
        return \Runtime\Unsafe\count_byte(\Runtime\Unsafe\offset($p, $from), $to - $from, \ord($needle));
    }
    $count = 0;
    $pos = $from;
    while (true) {
        $h = \Runtime\Unsafe\find(\Runtime\Unsafe\offset($p, $pos), $to - $pos, $q, $m);
        if ($h < 0) { break; }
        $count = $count + 1;
        $pos = $pos + $h + $m;
    }
    return $count;
}

/** `$subject` with its first `$hits` (its {@see __mc_count_hits}) matches of `$search` replaced: one exact-size output, each run copied once. */
function __mc_replace_hits(string $search, string $replace, string $subject, int $hits): string
{
    $n = \strlen($subject);
    $sLen = \strlen($search);
    $rLen = \strlen($replace);
    $p = \Runtime\Unsafe\addr($subject);
    $q = \Runtime\Unsafe\addr($search);
    $r = \Runtime\Unsafe\addr($replace);
    $out = \Runtime\Unsafe\str_alloc($n + $hits * ($rLen - $sLen));
    $o = \Runtime\Unsafe\addr($out);
    if ($sLen === 1 && $rLen === 1) {
        // one byte for another: every match ($hits counted them all), no runs to copy
        \Runtime\Unsafe\replace_byte($o, $p, $n, \ord($search), \ord($replace));
        return $out;
    }
    $pos = 0;
    $w = 0;
    while ($hits > 0) {
        $at = \Runtime\Unsafe\offset($p, $pos);
        $h = \Runtime\Unsafe\find($at, $n - $pos, $q, $sLen);
        \Runtime\Unsafe\copy(\Runtime\Unsafe\offset($o, $w), $at, $h);
        \Runtime\Unsafe\copy(\Runtime\Unsafe\offset($o, $w + $h), $r, $rLen);
        $w = $w + $h + $rLen;
        $pos = $pos + $h + $sLen;
        $hits = $hits - 1;
    }
    \Runtime\Unsafe\copy(\Runtime\Unsafe\offset($o, $w), \Runtime\Unsafe\offset($p, $pos), $n - $pos);
    return $out;
}

// `explode` lives in the PRELUDE (prelude/array_fns.php), not here: compiled
// standalone in the stdlib .o its bare-`array` return erased the element and
// box-tagged each segment into a vec[cell] (~0.7x php). Injected with the user
// program (gated on `explode(` in Main.php) it return-narrows to vec[string].

/** Uppercase the first character (1:1 with PHP `ucfirst`). */
function ucfirst(string $string): string
{
    if (\strlen($string) === 0) { return $string; }
    return \strtoupper(\substr($string, 0, 1)) . \substr($string, 1);
}

/** Lowercase the first character (1:1 with PHP `lcfirst`). */
function lcfirst(string $string): string
{
    if (\strlen($string) === 0) { return $string; }
    return \strtolower(\substr($string, 0, 1)) . \substr($string, 1);
}

/** Uppercase the first letter of each word (PHP `ucwords`; `$separators` takes `a..z` ranges). A byte is a word
 *  start when the byte before it, as already uppercased, is a separator. */
function ucwords(string $string, string $separators = " \t\r\n\x0C\x0B"): string
{
    $n = \strlen($string);
    $table = \__trim_table($separators);
    $t = \Runtime\Unsafe\addr($table);
    $p = \Runtime\Unsafe\addr($string);
    $cap = 1;
    $i = 0;
    while ($i < $n) {
        $c = \Runtime\Unsafe\load_u8($p, $i);
        if ($cap === 1 && $c >= 97 && $c <= 122) { break; }
        $cap = \Runtime\Unsafe\load_u8($t, $c);
        $i = $i + 1;
    }
    if ($i === $n) { return $string; }
    $out = \Runtime\Unsafe\str_alloc($n);
    $o = \Runtime\Unsafe\addr($out);
    \Runtime\Unsafe\copy($o, $p, $n);
    for (; $i < $n; $i = $i + 1) {
        $c = \Runtime\Unsafe\load_u8($p, $i);
        if ($cap === 1 && $c >= 97 && $c <= 122) {
            $c = $c - 32;
            \Runtime\Unsafe\store_u8($o, $i, $c);
        }
        $cap = \Runtime\Unsafe\load_u8($t, $c);
    }
    return $out;
}
/** Count non-overlapping occurrences of `$needle` in `$haystack` (PHP
 *  `substr_count`). The 2-argument call is a codegen builtin (memchr/memmem,
 *  see EmitLlvmBuiltins::biSubstrCount); this body serves the offset/length
 *  forms and is the bootstrap fallback. */
function substr_count(string $haystack, string $needle, int $offset = 0, ?int $length = null): int
{
    $nl = \strlen($needle);
    if ($nl === 0) {
        throw new \ValueError('substr_count(): Argument #2 ($needle) must not be empty');
    }
    $hl = \strlen($haystack);
    if ($offset < 0) { $offset = $offset + $hl; }
    if ($offset < 0 || $offset > $hl) {
        throw new \ValueError('substr_count(): Argument #3 ($offset) must be contained in argument #1 ($haystack)');
    }
    if ($length !== null) {
        if ($length < 0) { $length = $length + ($hl - $offset); }
        if ($length < 0 || $length > $hl - $offset) {
            throw new \ValueError('substr_count(): Argument #4 ($length) must be contained in argument #1 ($haystack)');
        }
        $hl = $offset + $length;
    }
    return \__mc_count_hits($haystack, $offset, $hl, $needle);
}

/**
 * Byte-difference comparison, php.net `strcmp` semantics.
 *
 * ⚠ Same reason to exist as {@see strstr}: without a global declaration a
 * user's `strcmp()` bound to the C one through the bare-name alias, and C
 * strings stop at the first NUL — so `strcmp("a\0b", "a\0c")` answered **0**,
 * "these are equal", for two strings that are not. Any comparison of binary
 * data, a hash or a token was affected, silently.
 *
 * PHP 8 returns the byte DIFFERENCE at the first mismatch (`strcmp('z','a')` is
 * 25, not 1), bytes taken UNSIGNED (`"\xff"` vs `"\x01"` is 254). When one
 * string is a prefix of the other it returns -1 / 1 rather than the length
 * difference. Both pinned by docs/audit/probes/cap_str_capture_family.php.
 */
function strcmp(string $string1, string $string2): int
{
    return \__mc_str_cmp_bytes($string1, $string2, -1, false);
}

/** `strcmp` over at most `$length` leading bytes. */
function strncmp(string $string1, string $string2, int $length): int
{
    if ($length < 0) {
        throw new \ValueError('strncmp(): Argument #3 ($length) must be greater than or equal to 0');
    }
    return \__mc_str_cmp_bytes($string1, $string2, $length, false);
}

/** `strcmp` with ASCII case folding. Bytes >= 0x80 are never folded. */
function strcasecmp(string $string1, string $string2): int
{
    return \__mc_str_cmp_bytes($string1, $string2, -1, true);
}

/** `strncmp` with ASCII case folding. */
function strncasecmp(string $string1, string $string2, int $length): int
{
    if ($length < 0) {
        throw new \ValueError('strncasecmp(): Argument #3 ($length) must be greater than or equal to 0');
    }
    return \__mc_str_cmp_bytes($string1, $string2, $length, true);
}

/**
 * The one comparison body behind strcmp/strncmp/strcasecmp/strncasecmp.
 *
 * `$limit` < 0 means "whole string". The prefix rule only applies to what is
 * actually compared: `strncmp('ab', 'abc', 2)` is 0 because the window ends
 * before the lengths diverge.
 *
 * @param int $limit  max bytes to compare, or -1 for all
 */
function __mc_str_cmp_bytes(string $a, string $b, int $limit, bool $fold): int
{
    $la = \strlen($a);
    $lb = \strlen($b);
    if ($limit >= 0) {
        if ($la > $limit) { $la = $limit; }
        if ($lb > $limit) { $lb = $limit; }
    }
    $n = $la < $lb ? $la : $lb;
    for ($i = 0; $i < $n; $i = $i + 1) {
        $ca = \ord(\substr($a, $i, 1));
        $cb = \ord(\substr($b, $i, 1));
        if ($fold) {
            if ($ca >= 65 && $ca <= 90) { $ca = $ca + 32; }
            if ($cb >= 65 && $cb <= 90) { $cb = $cb + 32; }
        }
        if ($ca !== $cb) {
            return $ca - $cb;
        }
    }
    if ($la === $lb) {
        return 0;
    }
    return $la < $lb ? -1 : 1;
}

/**
 * First occurrence of `$needle` in `$haystack`, or false — php.net semantics.
 *
 * ⚠ This function has to EXIST, not merely be correct. `Runtime\Libc` binds the
 * C `strstr`, and {@see \Compile\Mir\Passes\LowerFromAst} registers a bare-name
 * alias for every namespaced extern whose short name is unique, which
 * `resolveCallName` consults when no global declaration matches. With nothing
 * declared here, a user's `strstr()` bound straight to C's — returning a raw
 * `char*` that surfaced in PHP as an integer, and stopping at the first NUL.
 * It compiled, it linked, it ran. Declaring it globally makes the
 * `fnDecls[bare]` step win first.
 *
 * Built on `strpos`, which is a codegen builtin and length-aware, so an
 * embedded NUL in either argument behaves.
 */
function strstr(string $haystack, string $needle, bool $before_needle = false): string|false
{
    $pos = \strpos($haystack, $needle);
    if ($pos === false) {
        return false;
    }
    return $before_needle ? \substr($haystack, 0, $pos) : \substr($haystack, $pos);
}

/** `strchr` is an alias of `strstr` in PHP — not a byte search, despite the name. */
function strchr(string $haystack, string $needle, bool $before_needle = false): string|false
{
    return \strstr($haystack, $needle, $before_needle);
}

/**
 * From the LAST occurrence of `$needle`'s first byte to the end of the string,
 * or false.
 *
 * Two quirks that are easy to get wrong and are pinned by
 * docs/audit/probes/cap_str_capture_family.php: only the FIRST BYTE of
 * `$needle` is searched for (`strrchr('a/b#c', '#/')` is `'#c'`), and an EMPTY
 * needle returns false rather than the whole string — the opposite of `strstr`.
 */
function strrchr(string $haystack, string $needle, bool $before_needle = false): string|false
{
    if (\strlen($needle) === 0) {
        return false;
    }
    $pos = \strrpos($haystack, \substr($needle, 0, 1));
    if ($pos === false) {
        return false;
    }
    return $before_needle ? \substr($haystack, 0, $pos) : \substr($haystack, $pos);
}

/** Reverse a string byte-wise (1:1 with PHP `strrev`). */
function strrev(string $string): string
{
    $n = \strlen($string);
    if ($n < 2) { return $string; }
    $p = \Runtime\Unsafe\addr($string);
    $out = \Runtime\Unsafe\str_alloc($n);
    $o = \Runtime\Unsafe\addr($out);
    $i = 0;
    // eight bytes at a time: swap the bytes of each pair, the pairs of each half, then the halves
    for (; $i + 8 <= $n; $i = $i + 8) {
        $v = \Runtime\Unsafe\load_i64($p, $i);
        $v = (($v & 0x00FF00FF00FF00FF) << 8) | (($v >> 8) & 0x00FF00FF00FF00FF);
        $v = (($v & 0x0000FFFF0000FFFF) << 16) | (($v >> 16) & 0x0000FFFF0000FFFF);
        $v = ($v << 32) | (($v >> 32) & 0xFFFFFFFF);
        \Runtime\Unsafe\store_i64($o, $n - 8 - $i, $v);
    }
    for (; $i < $n; $i = $i + 1) {
        \Runtime\Unsafe\store_u8($o, $n - 1 - $i, \Runtime\Unsafe\load_u8($p, $i));
    }
    return $out;
}

/**
 * Pad a string to `$len` with `$pad`. `$type`: 0 = STR_PAD_LEFT,
 * 1 = STR_PAD_RIGHT (default), 2 = STR_PAD_BOTH — matching PHP's
 * constant values, so `str_pad($s, $n, $p, STR_PAD_LEFT)` works.
 */
function str_pad(string $string, int $length, string $pad_string = " ", int $pad_type = 1): string
{
    $sl = \strlen($string);
    if ($sl >= $length) { return $string; }
    $pl = \strlen($pad_string);
    if ($pl === 0) {
        throw new \ValueError('str_pad(): Argument #3 ($pad_string) must not be empty');
    }
    if ($pad_type < 0 || $pad_type > 2) {
        throw new \ValueError('str_pad(): Argument #4 ($pad_type) must be STR_PAD_LEFT, STR_PAD_RIGHT, or STR_PAD_BOTH');
    }
    $need = $length - $sl;
    $left = $pad_type === 0 ? $need : ($pad_type === 2 ? $need >> 1 : 0);
    $out = \Runtime\Unsafe\str_alloc($length);
    $o = \Runtime\Unsafe\addr($out);
    $q = \Runtime\Unsafe\addr($pad_string);
    \Runtime\Unsafe\copy(\Runtime\Unsafe\offset($o, $left), \Runtime\Unsafe\addr($string), $sl);
    // the left run, then the right one: the pad once, then the written prefix doubled
    $at = 0;
    $run = $left;
    for ($side = 0; $side < 2; $side = $side + 1) {
        if ($run > 0) {
            $done = $pl < $run ? $pl : $run;
            $to = \Runtime\Unsafe\offset($o, $at);
            \Runtime\Unsafe\copy($to, $q, $done);
            while ($done < $run) {
                $k = $done < $run - $done ? $done : $run - $done;
                \Runtime\Unsafe\copy(\Runtime\Unsafe\offset($to, $done), $to, $k);
                $done = $done + $k;
            }
        }
        $at = $left + $sl;
        $run = $need - $left;
    }
    return $out;
}

/**
 * `number_format` — format `$num` with grouped thousands and a fixed number
 * of decimals (rounding half away from zero). Integer-unit arithmetic avoids
 * float-formatting drift.
 */
function number_format(float $num, int $decimals = 0, string $dec_point = ".", string $thousands_sep = ","): string
{
    if ($decimals < -2147483648 || $decimals > 2147483647) {
        throw new \ValueError('number_format(): Argument #2 ($decimals) must be between -2147483648 and 2147483647');
    }
    if (\is_nan($num)) { return "nan"; }
    if (\is_infinite($num)) { return "inf"; }
    $neg = $num < 0.0;
    if ($neg) { $num = -$num; }
    $factor = 1;
    $i = 0;
    while ($i < $decimals) { $factor = $factor * 10; $i = $i + 1; }
    // Pre-round at $decimals FIRST (php_round semantics — cancels the binary
    // representation error so number_format(1.005, 2) is "1.01", not "1.00"),
    // then take the smallest-unit integer count, half away from zero.
    $num = \round($num, $decimals);
    if ($num * (float)$factor >= 9.0e18) {
        // beyond int range the float is integral: print its exact digits
        $intStr = \sprintf("%.0f", $num);
        $frac = 0;
        $scaled = 1;
    } else {
        $scaled = (int)($num * (float)$factor + 0.5);
        $intPart = \intdiv($scaled, $factor);
        $frac = $scaled - $intPart * $factor;
        $intStr = (string)$intPart;
    }
    // Group the integer digits in threes from the right.
    $n = \strlen($intStr);
    $grouped = "";
    $j = 0;
    while ($j < $n) {
        if ($j > 0 && ($n - $j) % 3 === 0) { $grouped = $grouped . $thousands_sep; }
        $grouped = $grouped . \substr($intStr, $j, 1);
        $j = $j + 1;
    }
    $result = $grouped;
    if ($decimals > 0) {
        $fracStr = (string)$frac;
        while (\strlen($fracStr) < $decimals) { $fracStr = "0" . $fracStr; }
        $result = $result . $dec_point . $fracStr;
    }
    if ($neg && $scaled !== 0) { $result = "-" . $result; }
    return $result;
}

/** Insert `<br />` (or `<br>` when not xhtml) before each newline sequence,
 *  keeping the newline itself (PHP `nl2br`). Handles \r\n, \n\r, \n, \r. */
function nl2br(string $s, bool $is_xhtml = true): string
{
    $br = $is_xhtml ? "<br />" : "<br>";
    $n = \strlen($s);
    $out = "";
    $start = 0;
    $i = 0;
    while ($i < $n) {
        $c = \ord($s[$i]);
        if ($c !== 10 && $c !== 13) { $i = $i + 1; continue; }
        $j = $i + 1;
        // A two-char sequence (\r\n or \n\r) stays together after the tag.
        if ($j < $n) {
            $d = \ord($s[$j]);
            if (($d === 10 || $d === 13) && $d !== $c) { $j = $j + 1; }
        }
        $out = $out . \substr($s, $start, $i - $start) . $br . \substr($s, $i, $j - $i);
        $i = $j;
        $start = $j;
    }
    if ($start === 0) { return $s; }
    return $out . \substr($s, $start, $n - $start);
}

/** Words in `$s` (PHP `str_word_count`). A word is a maximal run of alphabetic
 *  characters, optionally containing `'` and `-` (PHP's default locale set).
 *  format 0 → the count; 1 → a list of the words; 2 → words keyed by their
 *  starting offset. */
function str_word_count(string $string, int $format = 0, ?string $characters = null): int|array
{
    if ($format < 0 || $format > 2) {
        throw new \ValueError('str_word_count(): Argument #2 ($format) must be a valid format value');
    }
    $extra = $characters ?? '';
    $user = \__trim_table($extra);
    $p = 0;
    $e = \strlen($string);
    // php: a leading ' or - and a trailing - are not part of a word unless $characters has them
    if ($e > 0 && (($string[0] === "'" && $user[39] === "\0") || ($string[0] === '-' && $user[45] === "\0"))) { $p = 1; }
    if ($e > 0 && $string[$e - 1] === '-' && $user[45] === "\0") { $e = $e - 1; }
    $table = \__mc_word_table($extra);
    if ($format === 0) { return \__mc_word_count($string, $table, $p, $e); }
    /** @var array<int,string> $words */
    $words = [];
    while ($p < $e) {
        $q = \__mc_word_end($string, $table, $p, $e);
        if ($q > $p) {
            if ($format === 1) { $words[] = \substr($string, $p, $q - $p); }
            else { $words[$p] = \substr($string, $p, $q - $p); }
        }
        $p = $q + 1;
    }
    return $words;
}

/** The 256-byte table (0 / 1) of the bytes a str_word_count word is made of; the last one is kept. */
function __mc_word_table(string $characters): string
{
    static $last = '';
    static $tab = '';
    if ($tab !== '' && $characters === $last) { return $tab; }
    $user = \__trim_table($characters);
    $t = \Runtime\Unsafe\str_alloc(256);
    $tp = \Runtime\Unsafe\addr($t);
    \Runtime\Unsafe\copy($tp, \Runtime\Unsafe\addr($user), 256);
    \Runtime\Unsafe\store_u8($tp, 39, 1);
    \Runtime\Unsafe\store_u8($tp, 45, 1);
    for ($c = 65; $c <= 90; $c = $c + 1) {
        \Runtime\Unsafe\store_u8($tp, $c, 1);
        \Runtime\Unsafe\store_u8($tp, $c + 32, 1);
    }
    $last = $characters;
    $tab = $t;
    return $t;
}

/** How many runs of `$table` bytes `$s` has in `[$from, $to)`. */
function __mc_word_count(string $s, string $table, int $from, int $to): int
{
    $p = \Runtime\Unsafe\addr($s);
    $t = \Runtime\Unsafe\addr($table);
    $count = 0;
    $prev = 0;
    for ($i = $from; $i < $to; $i = $i + 1) {
        $w = \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i));
        $count = $count + ($w & ($prev ^ 1));
        $prev = $w;
    }
    return $count;
}

/** The first offset in `[$i, $to)` of `$s` whose byte is not in `$table`, else `$to`. */
function __mc_word_end(string $s, string $table, int $i, int $to): int
{
    $p = \Runtime\Unsafe\addr($s);
    $t = \Runtime\Unsafe\addr($table);
    while ($i < $to && \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i)) !== 0) { $i = $i + 1; }
    return $i;
}
/** Perl-style string increment backing the `++` operator on a string. A numeric
 *  string increments NUMERICALLY (int, or float when it has a `.`/`e`); an empty
 *  string becomes "1"; otherwise the rightmost alphanumeric advances with carry
 *  ('z'->'a', '9'->'0', 'Z'->'A'), and a carry off the front prepends '1'/'a'/'A'.
 *  A non-alphanumeric char stops the carry. `$v` arrives as the slot's cell so a
 *  chained `$s++` (already promoted to int/float) keeps incrementing numerically. */
function __mir_str_increment(mixed $v): mixed
{
    if (\is_int($v)) { return $v + 1; }
    if (\is_float($v)) { return $v + 1; }
    if ($v === null) { return 1; }
    if (\is_bool($v)) { return $v; }
    // Unboxing a cell hands back the CALLER's buffer, BORROWED — the `+1`
    // convention retains only what a callee keeps. This function mutates
    // (`$s[$i] = …`), and `__mir_str_set_char` writes in place when it is the sole
    // owner, so without an explicit copy the caller's own string changes under it:
    // `$out[] = $col; $col++;` in a loop filled the array with one aliased value.
    // PHP's `$s = (string)$v` IS a copy; make that copy real.
    $s = \substr((string)$v, 0);
    if (\is_numeric($s)) {
        if (\strpos($s, ".") !== false || \strpos($s, "e") !== false || \strpos($s, "E") !== false) {
            return ((float)$s) + 1.0;
        }
        return ((int)$s) + 1;
    }
    if ($s === "") { return "1"; }
    $i = \strlen($s) - 1;
    while ($i >= 0) {
        $c = $s[$i];
        if ($c >= "0" && $c <= "8") { $s[$i] = \chr(\ord($c) + 1); return $s; }
        if ($c === "9") { $s[$i] = "0"; $i = $i - 1; continue; }
        if ($c >= "a" && $c <= "y") { $s[$i] = \chr(\ord($c) + 1); return $s; }
        if ($c === "z") { $s[$i] = "a"; $i = $i - 1; continue; }
        if ($c >= "A" && $c <= "Y") { $s[$i] = \chr(\ord($c) + 1); return $s; }
        if ($c === "Z") { $s[$i] = "A"; $i = $i - 1; continue; }
        return $s;
    }
    $first = $s[0];
    if ($first === "0") { return "1" . $s; }
    if ($first === "a") { return "a" . $s; }
    if ($first === "A") { return "A" . $s; }
    return $s;
}

/** The `--` operator on a value whose kind is only known at run time: null
 *  stays null, a bool is untouched, a numeric string decrements NUMERICALLY,
 *  "" becomes -1, and any other string is left as it is (php has no Perl-style
 *  decrement). */
function __mir_str_decrement(mixed $v): mixed
{
    if (\is_int($v)) { return $v - 1; }
    if (\is_float($v)) { return $v - 1; }
    if ($v === null || \is_bool($v)) { return $v; }
    $s = (string)$v;
    if ($s === "") { return -1; }
    if (\is_numeric($s)) {
        if (\strpos($s, ".") !== false || \strpos($s, "e") !== false || \strpos($s, "E") !== false) {
            return ((float)$s) - 1.0;
        }
        return ((int)$s) - 1;
    }
    return $v;
}
