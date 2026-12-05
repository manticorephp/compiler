<?php

namespace Runtime\Unsafe;

// The unsafe surface of the stdlib (docs/design/native/unsafe-stdlib.md). An address is an `Ffi\Ptr`
// (an i64 at run time on both backends); an access is base + offset, no `+` on a Ptr. Nothing here
// checks a bound, a lifetime or a NUL. Callers: src/Runtime and prelude only (analyzer rule
// `unsafe.outside-runtime`). Every body is one step over a raw-memory builtin both backends and the
// pinned compiler already lower (str_bytes, peek_*/poke_*, int_to_ptr, ptr_offset, str_from_buffer)
// or a direct libc call, so each body is its own bootstrap fallback; the new codegen builtins are
// `__unsafe_str_alloc` and `__unsafe_checked` (each with a twin in Stdlib/BuiltinTwins.php).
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

/** The offset of the first byte `$byte` in `[$p, $p + $n)`, or -1. */
function find_byte(Ptr $p, int $n, int $byte): int
{
    if ($n <= 0) {
        return -1;
    }
    if (\__unsafe_checked()) {
        check(2, \ptr_to_int($p), 0, $n);
    }
    $r = \ptr_to_int(Libc\memchr($p, $byte, $n));
    return $r === 0 ? -1 : $r - \ptr_to_int($p);
}

/** How many bytes of `[$p, $p + $n)` are `$byte`. (Native: a vector loop, StdRuntime::COUNT_BYTE.) */
function count_byte(Ptr $p, int $n, int $byte): int
{
    $count = 0;
    $pos = 0;
    while (true) {
        $h = find_byte(offset($p, $pos), $n - $pos, $byte);
        if ($h < 0) {
            return $count;
        }
        $count = $count + 1;
        $pos = $pos + $h + 1;
    }
}

/**
 * `[$dst, $dst + $n)` := `[$src, $src + $n)` with every byte `$from` written as `$to`; the two ranges do not overlap.
 * (Native: a vector loop, StdRuntime::REPLACE_BYTE.)
 */
function replace_byte(Ptr $dst, Ptr $src, int $n, int $from, int $to): void
{
    copy($dst, $src, $n);
    $pos = 0;
    while (true) {
        $h = find_byte(offset($src, $pos), $n - $pos, $from);
        if ($h < 0) {
            return;
        }
        store_u8($dst, $pos + $h, $to);
        $pos = $pos + $h + 1;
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
    // the first byte by find_byte (a vector scan natively), the rest compared in place: libc memmem's setup costs more
    // than a short needle's whole search; past 8 false starts (a periodic haystack) memmem's linear bound takes over
    $c = \peek_u8($q, 0);
    $last = $n - $m;
    $pos = 0;
    $miss = 0;
    while ($pos <= $last && $miss < 8) {
        $h = find_byte(offset($p, $pos), $last - $pos + 1, $c);
        if ($h < 0) {
            return -1;
        }
        $pos = $pos + $h;
        $i = 1;
        while ($i < $m && \peek_u8($p, $pos + $i) === \peek_u8($q, $i)) {
            $i = $i + 1;
        }
        if ($i === $m) {
            return $pos;
        }
        $pos = $pos + 1;
        $miss = $miss + 1;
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

/**
 * `MANTICORE_UNSAFE_CHECK=1` (unsafe-stdlib.md §4): `$op` 0 / 1 records `[$p, $p + $n)` read-only / writable (a
 * string's bytes, from {@see addr} / {@see str_alloc}); 2 / 3 checks that the read / write `[$p + $off, … + $n)`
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
        $w = $op === 1 || ($old >= 0 && ($old >> 1) === $p + $n && ($old & 1) === 1) ? 1 : 0;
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
    $msg = 'UNSAFE CHECK: ' . ($op === 2 ? 'read' : 'write') . ' of ' . $n . ' bytes at 0x' . \dechex($a) . ' is outside every '
        . ($op === 2 ? '' : 'writable ') . "string range\n";
    \flush();
    Libc\write(2, $msg, \strlen($msg));
    Libc\sys_exit_raw(134);
}
