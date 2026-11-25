<?php

namespace Runtime\Unsafe;

// The unsafe surface of the stdlib (docs/design/native/unsafe-stdlib.md). Addresses are plain
// `int`s; nothing here checks a bound, a lifetime or a NUL. Callers: src/Runtime and prelude only.
// Every body is one step over a raw-memory builtin both backends and the pinned compiler already
// lower (str_bytes, peek_*/poke_*, int_to_ptr, str_from_buffer) or a direct libc call, so each body
// is its own bootstrap fallback; the one new codegen builtin is `__unsafe_str_alloc`.

use Runtime\Libc;

/** The address of `$s`'s first byte. A borrow: valid while `$s` lives; write through it only into a string from {@see str_alloc}. */
function addr(string $s): int
{
    return \str_bytes($s);
}

function load_u8(int $p): int
{
    return \peek_u8(\int_to_ptr($p), 0);
}

function store_u8(int $p, int $v): void
{
    \poke_i8(\int_to_ptr($p), 0, $v);
}

function load_i64(int $p): int
{
    return \peek_i64(\int_to_ptr($p), 0);
}

function store_i64(int $p, int $v): void
{
    \poke_i64(\int_to_ptr($p), 0, $v);
}

/** The offset of the first byte `$byte` in `[$p, $p + $n)`, or -1. */
function find_byte(int $p, int $n, int $byte): int
{
    if ($n <= 0) {
        return -1;
    }
    $r = \ptr_to_int(Libc\memchr(\int_to_ptr($p), $byte, $n));
    return $r === 0 ? -1 : $r - $p;
}

/** The offset of the first `[$q, $q + $m)` in `[$p, $p + $n)`, or -1 (`$m` > 0). */
function find(int $p, int $n, int $q, int $m): int
{
    if ($m === 1) {
        return find_byte($p, $n, load_u8($q));
    }
    if ($m > $n) {
        return -1;
    }
    $r = \ptr_to_int(Libc\memmem(\int_to_ptr($p), $n, \int_to_ptr($q), $m));
    return $r === 0 ? -1 : $r - $p;
}

function copy(int $dst, int $src, int $n): void
{
    if ($n > 0) {
        Libc\memcpy(\int_to_ptr($dst), \int_to_ptr($src), $n);
    }
}

/** A fresh string holding a copy of `[$p, $p + $n)`. */
function str_from(int $p, int $n): string
{
    return \str_from_buffer(\int_to_ptr($p), $n);
}

/** A fresh, unshared string of `$len` bytes (contents unspecified, NUL past the end), to fill through {@see addr}. */
function str_alloc(int $len): string
{
    return \__unsafe_str_alloc($len);
}
