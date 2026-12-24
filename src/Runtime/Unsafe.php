<?php

namespace Runtime\Unsafe;

// The unsafe surface of the stdlib (docs/design/native/unsafe-stdlib.md). An address is an `Ffi\Ptr`
// (an i64 at run time on both backends); an access is base + offset, no `+` on a Ptr. Nothing here
// checks a bound, a lifetime or a NUL. Callers: src/Runtime and prelude only (analyzer rule
// `unsafe.outside-runtime`). Every body is one step over a raw-memory builtin both backends and the
// pinned compiler already lower (str_bytes, peek_*/poke_*, int_to_ptr, ptr_offset, str_from_buffer)
// or a direct libc call, so each body is its own bootstrap fallback; the new codegen builtins are
// `__unsafe_str_alloc`, `__unsafe_utf8_flags`, `__unsafe_utf8_mark`, `__unsafe_checked` and `__native_backend` (each with a twin in Stdlib/BuiltinTwins.php).
// The `…16` ops are one LIR op each natively and scalar loops on LLVM, so a byte scan asks `__native_backend()`:
// blocks there, libc memchr on LLVM.
// `MANTICORE_UNSAFE_CHECK=1` turns on the range check of every op ({@see check}).

use Ffi\Ptr;
use Runtime\Libc;

/** The address of `$s`'s first byte. A borrow: valid while `$s` lives; write through it only into a string from {@see str_alloc}. */
function addr(string $s): Ptr
{
    $p = \int_to_ptr(\str_bytes($s));
    if (\__unsafe_checked()) {
        check(0, \ptr_to_int($p), 0, \strlen($s));
    }
    return $p;
}

/** `$p + $off`. */
function offset(Ptr $p, int $off): Ptr
{
    return \ptr_offset($p, $off);
}

/** `$a - $b` in bytes. */
function diff(Ptr $a, Ptr $b): int
{
    return \ptr_to_int($a) - \ptr_to_int($b);
}

function load_u8(Ptr $p, int $off = 0): int
{
    if (\__unsafe_checked()) {
        check(2, \ptr_to_int($p), $off, 1);
    }
    return \peek_u8($p, $off);
}

function store_u8(Ptr $p, int $off, int $v): void
{
    if (\__unsafe_checked()) {
        check(3, \ptr_to_int($p), $off, 1);
    }
    \poke_i8($p, $off, $v);
}

function load_i64(Ptr $p, int $off = 0): int
{
    if (\__unsafe_checked()) {
        check(2, \ptr_to_int($p), $off, 8);
    }
    return \peek_i64($p, $off);
}

function store_i64(Ptr $p, int $off, int $v): void
{
    if (\__unsafe_checked()) {
        check(3, \ptr_to_int($p), $off, 8);
    }
    \poke_i64($p, $off, $v);
}

/** The index 0..15 of the first byte `$byte` (its low 8 bits) in the 16 bytes at `$p + $off`, 16 when none. (Native: one LIR op, as every `…16` below.) */
function find16(Ptr $p, int $off, int $byte): int
{
    if (\__unsafe_checked()) {
        check(2, \ptr_to_int($p), $off, 16);
    }
    $c = $byte & 255;
    $i = 0;
    while ($i < 16 && \peek_u8($p, $off + $i) !== $c) {
        $i = $i + 1;
    }
    return $i;
}

/** How many of the 16 bytes at `$p + $off` are `$byte` (its low 8 bits). */
function count16(Ptr $p, int $off, int $byte): int
{
    if (\__unsafe_checked()) {
        check(2, \ptr_to_int($p), $off, 16);
    }
    $c = $byte & 255;
    $k = 0;
    for ($i = 0; $i < 16; $i = $i + 1) {
        if (\peek_u8($p, $off + $i) === $c) {
            $k = $k + 1;
        }
    }
    return $k;
}

/** The 16 bytes at `$dst + $off` := those at `$src + $off` with every byte `$from` written as `$to` (low 8 bits of each); the two ranges do not overlap. */
function replace16(Ptr $dst, Ptr $src, int $off, int $from, int $to): void
{
    if (\__unsafe_checked()) {
        check(3, \ptr_to_int($dst), $off, 16);
        check(2, \ptr_to_int($src), $off, 16);
    }
    $c = $from & 255;
    for ($i = 0; $i < 16; $i = $i + 1) {
        $b = \peek_u8($src, $off + $i);
        \poke_i8($dst, $off + $i, $b === $c ? $to : $b);
    }
}

/** The 16 bytes at `$dst + $dstOff` := those at `$src + $srcOff` in reverse order; the two ranges do not overlap. */
function reverse16(Ptr $dst, Ptr $src, int $dstOff, int $srcOff): void
{
    if (\__unsafe_checked()) {
        check(3, \ptr_to_int($dst), $dstOff, 16);
        check(2, \ptr_to_int($src), $srcOff, 16);
    }
    for ($i = 0; $i < 16; $i = $i + 1) {
        \poke_i8($dst, $dstOff + 15 - $i, \peek_u8($src, $srcOff + $i));
    }
}

/**
 * Each of the 16 bytes at `$src + $srcOff` (0..63; any other gives an unspecified byte, and fails a checked build) as its entry in the 64-byte
 * `$table64`, to `$dst + $dstOff`; the two ranges are one or do not overlap.
 */
function lookup16(Ptr $dst, Ptr $src, int $dstOff, int $srcOff, Ptr $table64): void
{
    if (\__unsafe_checked()) {
        check(3, \ptr_to_int($dst), $dstOff, 16);
        check(2, \ptr_to_int($src), $srcOff, 16);
        check(2, \ptr_to_int($table64), 0, 64);
        for ($i = 0; $i < 16; $i = $i + 1) {
            $b = \peek_u8($src, $srcOff + $i);
            if ($b > 63) {
                fail('lookup16 of byte ' . $b . ', past its 64-byte table');
            }
        }
    }
    for ($i = 0; $i < 16; $i = $i + 1) {
        \poke_i8($dst, $dstOff + $i, \peek_u8($table64, \peek_u8($src, $srcOff + $i) & 63));
    }
}

/** {@see lookup16} for any source byte, through a 128-byte table: a byte past 127 gives 255. */
function map16(Ptr $dst, Ptr $src, int $dstOff, int $srcOff, Ptr $table128): void
{
    if (\__unsafe_checked()) {
        check(3, \ptr_to_int($dst), $dstOff, 16);
        check(2, \ptr_to_int($src), $srcOff, 16);
        check(2, \ptr_to_int($table128), 0, 128);
    }
    for ($i = 0; $i < 16; $i = $i + 1) {
        $b = \peek_u8($src, $srcOff + $i);
        \poke_i8($dst, $dstOff + $i, $b < 128 ? \peek_u8($table128, $b) : 255);
    }
}

/** The 16 bytes at `$dst + $off` := those at `$src + $off` with bit 0x20 flipped in every byte of `[$lo, $hi]` (low 8 bits of each); the two ranges do not overlap. */
function flip16(Ptr $dst, Ptr $src, int $off, int $lo, int $hi): void
{
    if (\__unsafe_checked()) {
        check(3, \ptr_to_int($dst), $off, 16);
        check(2, \ptr_to_int($src), $off, 16);
    }
    $from = $lo & 255;
    $to = $hi & 255;
    for ($i = 0; $i < 16; $i = $i + 1) {
        $b = \peek_u8($src, $off + $i);
        \poke_i8($dst, $off + $i, $b >= $from && $b <= $to ? $b ^ 32 : $b);
    }
}

/** `[$dst, $dst + $n)` := `[$src, $src + $n)` with bit 0x20 flipped in every byte of `[$lo, $hi]` (0..255): an ASCII case change. The two ranges do not overlap. */
function flip_case(Ptr $dst, Ptr $src, int $n, int $lo, int $hi): void
{
    $i = 0;
    while ($i + 16 <= $n) {
        flip16($dst, $src, $i, $lo, $hi);
        $i = $i + 16;
    }
    if ($n >= 16) {
        // the last 16 bytes once more, overlapping (from the unchanged source)
        flip16($dst, $src, $n - 16, $lo, $hi);
        return;
    }
    if ($n >= 8 && $lo <= $hi && $hi < 128) {
        // 8..15 bytes of an ASCII range: the first and the last word, overlapping (SWAR: per byte, `0x80 - lo` and
        // `0x7F - hi` carry into the high bit of a byte at or past each bound; a byte in range has exactly one, and
        // only a byte < 0x80 counts)
        $addLo = \Manticore\wrapping_mul(0x80 - $lo, 0x0101010101010101);
        $addHi = (0x7F - $hi) * 0x0101010101010101;
        for ($k = 0; $k < 2; $k = $k + 1) {
            $at = $k === 0 ? 0 : $n - 8;
            $w = load_i64($src, $at);
            $h = $w & 0x7F7F7F7F7F7F7F7F;
            $m = (\Manticore\wrapping_add($h, $addLo) ^ \Manticore\wrapping_add($h, $addHi)) & ~$w & ~0x7F7F7F7F7F7F7F7F;
            store_i64($dst, $at, $w ^ (($m >> 2) & 0x2020202020202020));
        }
        return;
    }
    while ($i < $n) {
        $b = load_u8($src, $i);
        store_u8($dst, $i, $b >= $lo && $b <= $hi ? $b ^ 32 : $b);
        $i = $i + 1;
    }
}

/** The index 0..15 of the first of the 16 bytes at `$p + $off` that is in the 256-bit set `$m0..$m3` (byte `b` is bit `b & 63` of word `b >> 6`), 16 when none. */
function find_set16(Ptr $p, int $off, int $m0, int $m1, int $m2, int $m3): int
{
    if (\__unsafe_checked()) {
        check(2, \ptr_to_int($p), $off, 16);
    }
    for ($i = 0; $i < 16; $i = $i + 1) {
        $o = \peek_u8($p, $off + $i);
        $w = $o >> 6;
        $set = $w === 0 ? $m0 : ($w === 1 ? $m1 : ($w === 2 ? $m2 : $m3));
        if ((($set >> ($o & 63)) & 1) === 1) {
            return $i;
        }
    }
    return 16;
}

/** Whether {@see find_set16} is a vector op here (arm64 native, a constant there); elsewhere {@see find_set} goes byte by byte. */
function vec_find_set(): bool
{
    return false;
}

/** The offset of the first byte of `[$p, $p + $n)` whose membership in the set `$m0..$m3` ({@see find_set16}) is `$member`, or -1. */
function find_set(Ptr $p, int $n, int $m0, int $m1, int $m2, int $m3, bool $member): int
{
    if (\__unsafe_checked() && $n > 0) {
        check(2, \ptr_to_int($p), 0, $n);
    }
    $i = 0;
    if ($n >= 16 && vec_find_set()) {
        $x = $member ? 0 : -1;
        $a = $m0 ^ $x;
        $b = $m1 ^ $x;
        $c = $m2 ^ $x;
        $d = $m3 ^ $x;
        while ($i + 16 <= $n) {
            $k = find_set16($p, $i, $a, $b, $c, $d);
            if ($k < 16) {
                return $i + $k;
            }
            $i = $i + 16;
        }
        if ($i === $n) {
            return -1;
        }
        // the last 16 bytes, overlapping: the ones before `$i` already missed
        $k = find_set16($p, $n - 16, $a, $b, $c, $d);
        return $k < 16 ? $n - 16 + $k : -1;
    }
    $want = $member ? 1 : 0;
    while ($i < $n) {
        $o = \peek_u8($p, $i);
        $w = $o >> 6;
        $set = $w === 0 ? $m0 : ($w === 1 ? $m1 : ($w === 2 ? $m2 : $m3));
        if ((($set >> ($o & 63)) & 1) === $want) {
            return $i;
        }
        $i = $i + 1;
    }
    return -1;
}

/** The index 0..15 of the first of the 16 bytes at `$p + $off` that is >= 0x80, 16 when none. */
function find_high16(Ptr $p, int $off): int
{
    if (\__unsafe_checked()) {
        check(2, \ptr_to_int($p), $off, 16);
    }
    $i = 0;
    while ($i < 16 && \peek_u8($p, $off + $i) < 0x80) {
        $i = $i + 1;
    }
    return $i;
}

/** How many leading bytes of `[$p, $p + $n)` are < 0x80. */
function ascii_len(Ptr $p, int $n): int
{
    if (\__unsafe_checked() && $n > 0) {
        check(2, \ptr_to_int($p), 0, $n);
    }
    $i = 0;
    while ($i + 16 <= $n) {
        $k = find_high16($p, $i);
        if ($k < 16) {
            return $i + $k;
        }
        $i = $i + 16;
    }
    if ($i < $n && $n >= 16) {
        // the last 16 bytes, overlapping: the ones before `$i` are ASCII
        $k = find_high16($p, $n - 16);
        return $k < 16 ? $n - 16 + $k : $n;
    }
    // `& ~0x7F…` keeps the top bit of each of the 8 bytes
    while ($i + 8 <= $n && (load_i64($p, $i) & ~0x7F7F7F7F7F7F7F7F) === 0) {
        $i = $i + 8;
    }
    while ($i < $n && load_u8($p, $i) < 0x80) {
        $i = $i + 1;
    }
    return $i;
}

/** The offset of the first byte `$byte` in `[$p, $p + $n)`, or -1. */
function find_byte(Ptr $p, int $n, int $byte): int
{
    if (\__unsafe_checked() && $n > 0) {
        check(2, \ptr_to_int($p), 0, $n);
    }
    if (!\__native_backend()) {
        if ($n <= 0) {
            return -1;
        }
        $r = \ptr_to_int(Libc\memchr($p, $byte, $n));
        return $r === 0 ? -1 : $r - \ptr_to_int($p);
    }
    $i = 0;
    while ($i + 16 <= $n) {
        if ($i >= 64) {
            // past 64 bytes without a hit the rest goes to libc (wider loops than one vector per trip)
            $r = \ptr_to_int(Libc\memchr(offset($p, $i), $byte, $n - $i));
            return $r === 0 ? -1 : $r - \ptr_to_int($p);
        }
        $k = find16($p, $i, $byte);
        if ($k < 16) {
            return $i + $k;
        }
        $i = $i + 16;
    }
    $c = $byte & 255;
    while ($i < $n) {
        if (\peek_u8($p, $i) === $c) {
            return $i;
        }
        $i = $i + 1;
    }
    return -1;
}

/** How many bytes of `[$p, $p + $n)` are `$byte`. */
function count_byte(Ptr $p, int $n, int $byte): int
{
    $count = 0;
    $i = 0;
    if (!\__native_backend()) {
        while (true) {
            $h = find_byte(offset($p, $i), $n - $i, $byte);
            if ($h < 0) {
                return $count;
            }
            $count = $count + 1;
            $i = $i + $h + 1;
        }
    }
    while ($i + 16 <= $n) {
        $count = $count + count16($p, $i, $byte);
        $i = $i + 16;
    }
    $c = $byte & 255;
    while ($i < $n) {
        if (load_u8($p, $i) === $c) {
            $count = $count + 1;
        }
        $i = $i + 1;
    }
    return $count;
}

/** `[$dst, $dst + $n)` := `[$src, $src + $n)` with every byte `$from` written as `$to`; the two ranges do not overlap. */
function replace_byte(Ptr $dst, Ptr $src, int $n, int $from, int $to): void
{
    $i = 0;
    if (!\__native_backend()) {
        copy($dst, $src, $n);
        while (true) {
            $h = find_byte(offset($src, $i), $n - $i, $from);
            if ($h < 0) {
                return;
            }
            store_u8($dst, $i + $h, $to);
            $i = $i + $h + 1;
        }
    }
    while ($i + 16 <= $n) {
        replace16($dst, $src, $i, $from, $to);
        $i = $i + 16;
    }
    if ($n >= 16) {
        // the last 16 bytes once more, overlapping (the source is unchanged, so the bytes rewritten agree)
        replace16($dst, $src, $n - 16, $from, $to);
        return;
    }
    $c = $from & 255;
    while ($i < $n) {
        $b = load_u8($src, $i);
        store_u8($dst, $i, $b === $c ? $to : $b);
        $i = $i + 1;
    }
}

/** The offset of the first `[$q, $q + $m)` in `[$p, $p + $n)`, or -1 (`$m` > 0). */
function find(Ptr $p, int $n, Ptr $q, int $m): int
{
    if ($m === 1) {
        return find_byte($p, $n, \peek_u8($q, 0));
    }
    if ($m > $n) {
        return -1;
    }
    if (\__unsafe_checked()) {
        check(2, \ptr_to_int($p), 0, $n);
        check(2, \ptr_to_int($q), 0, $m);
    }
    // one byte of the needle by find_byte (a vector scan natively), the rest compared in place: libc memmem's setup costs
    // more than a short needle's whole search. An ASCII first byte is the pivot, and after its false starts (8, and one
    // per 8 bytes; 8 for a needle past 64 bytes) the last byte takes over; a non-ASCII first byte is every other byte of
    // non-Latin UTF-8, so there the last byte starts. After its false starts, memmem and its linear bound.
    $last = $n - $m;
    $pos = 0;
    $rate = $m <= 64 ? 3 : 62;
    $at = \peek_u8($q, 0) >= 0x80 ? $m - 1 : 0;
    while (true) {
        $c = \peek_u8($q, $at);
        $from = $pos;
        $miss = 0;
        while ($pos <= $last && $miss < 8 + (($pos - $from) >> $rate)) {
            $h = find_byte(offset($p, $pos + $at), $last - $pos + 1, $c);
            if ($h < 0) {
                return -1;
            }
            $pos = $pos + $h;
            $i = 0;
            while ($i < $m && \peek_u8($p, $pos + $i) === \peek_u8($q, $i)) {
                $i = $i + 1;
            }
            if ($i === $m) {
                return $pos;
            }
            $pos = $pos + 1;
            $miss = $miss + 1;
        }
        if ($at !== 0) {
            break;
        }
        $at = $m - 1;
    }
    if ($pos > $last) {
        return -1;
    }
    $r = \ptr_to_int(Libc\memmem(offset($p, $pos), $n - $pos, $q, $m));
    return $r === 0 ? -1 : $r - \ptr_to_int($p);
}

function copy(Ptr $dst, Ptr $src, int $n): void
{
    if ($n > 0) {
        if (\__unsafe_checked()) {
            check(3, \ptr_to_int($dst), 0, $n);
            check(2, \ptr_to_int($src), 0, $n);
        }
        Libc\memcpy($dst, $src, $n);
    }
}

/** A fresh string holding a copy of `[$p, $p + $n)`. */
function str_from(Ptr $p, int $n): string
{
    if (\__unsafe_checked() && $n > 0) {
        check(2, \ptr_to_int($p), 0, $n);
    }
    return \str_from_buffer($p, $n);
}

/** A fresh, unshared string of `$len` bytes (contents unspecified, NUL past the end), to fill through {@see addr}. */
function str_alloc(int $len): string
{
    $s = \__unsafe_str_alloc($len);
    if (\__unsafe_checked()) {
        check(1, \str_bytes($s), 0, $len);
    }
    return $s;
}

/** What the header of `$s` remembers about its bytes: 0 nothing, 2 well-formed UTF-8, 3 that and ASCII only. A string C code writes through a kept address must not be asked. */
function utf8_flags(string $s): int
{
    $f = \__unsafe_utf8_flags($s);
    if (\__unsafe_checked() && $f !== 0) {
        check_utf8($s, $f);
    }
    return $f;
}

/** The header of `$s` remembers `$flags` ({@see utf8_flags}): a scan of ALL its bytes found it. Any in-place change through the language or an FFI call forgets it. */
function utf8_mark(string $s, int $flags): void
{
    if (\__unsafe_checked()) {
        check_utf8($s, $flags);
        check(-1, \str_bytes($s), 0, \strlen($s));
    }
    \__unsafe_utf8_mark($s, $flags);
}

/** Checked build: the content bits `$flags` of `$s` against its bytes. */
function check_utf8(string $s, int $flags): void
{
    $real = \__mc_mb_u8_scan($s);
    if ($flags !== 2 && $flags !== 3 || ($real & $flags) !== $flags) {
        fail('the header of a ' . \strlen($s) . '-byte string says ' . ($flags === 3 ? 'ASCII' : 'valid UTF-8') . ', its bytes are not (flags ' . $flags . ', scan ' . $real . ')');
    }
}

/**
 * `MANTICORE_UNSAFE_CHECK=1` (unsafe-stdlib.md §4): `$op` 0 / 1 records `[$p, $p + $n)` read-only / writable (a
 * string's bytes, from {@see addr} / {@see str_alloc}), -1 ends writing ({@see utf8_mark}); 2 / 3 checks that the read / write `[$p + $off, … + $n)`
 * lies inside one recorded range, else prints `UNSAFE CHECK: …` and exits 134. Called only under `__unsafe_checked()`,
 * which is a constant false in a normal build, so the unchecked ops carry none of it.
 * ponytail: ranges are keyed by start and never dropped (a freed string's range stays valid until an `addr` of a new
 * string at the same address replaces it), and an access off a derived pointer scans every range; a lifetime-exact
 * table needs a hook in the string release.
 */
function check(int $op, int $p, int $off, int $n): void
{
    /** @var array<int, int> $ranges start → end * 2 + writable */
    static $ranges = [];
    if ($op < 2) {
        $old = $ranges[$p] ?? -1;
        $w = $op === 1 || ($op === 0 && $old >= 0 && ($old >> 1) === $p + $n && ($old & 1) === 1) ? 1 : 0;
        $ranges[$p] = (($p + $n) << 1) | $w;
        return;
    }
    $a = $p + $off;
    $e = $ranges[$p] ?? -1;
    if ($off >= 0 && $n >= 0 && $e >= 0 && $a + $n <= ($e >> 1) && ($op === 2 || ($e & 1) === 1)) {
        return;
    }
    foreach ($ranges as $s => $v) {
        if ($s <= $a && $n >= 0 && $a + $n <= ($v >> 1) && ($op === 2 || ($v & 1) === 1)) {
            return;
        }
    }
    fail(($op === 2 ? 'read' : 'write') . ' of ' . $n . ' bytes at 0x' . \dechex($a) . ' is outside every '
        . ($op === 2 ? '' : 'writable ') . 'string range');
}

/** Ends a checked build's program: `UNSAFE CHECK: $what`, exit 134. */
function fail(string $what): void
{
    $msg = 'UNSAFE CHECK: ' . $what . "\n";
    \flush();
    Libc\write(2, $msg, \strlen($msg));
    Libc\sys_exit_raw(134);
}
