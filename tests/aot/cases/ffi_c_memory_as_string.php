<?php
// A C pointer handed to a `string` parameter of an FFI binding is not a PHP string: the bytes in front of it are neither read nor written.
// Not difftestable (binds C symbols): the expected output is written by hand.

#[\Ffi\Library('c'), \Ffi\Symbol('malloc')]
function fh_malloc(#[\Ffi\CType('size_t')] int $n): \Ffi\Ptr {}
#[\Ffi\Library('c'), \Ffi\Symbol('free')]
function fh_free(\Ffi\Ptr $p): void {}
#[\Ffi\Library('c'), \Ffi\Symbol('strnlen'), \Ffi\CType('size_t')]
function fh_strnlen(string $p, #[\Ffi\CType('size_t')] int $n): int { return 0; }
#[\Ffi\Library('c'), \Ffi\Symbol('strncmp'), \Ffi\CType('int')]
function fh_strncmp(string $a, string $b, #[\Ffi\CType('size_t')] int $n): int { return 0; }
#[\Ffi\Library('c'), \Ffi\Symbol('memcpy')]
function fh_memcpy(string $d, string $s, #[\Ffi\CType('size_t')] int $n): \Ffi\Ptr {}

function made(int $n, string $c): string { $s = ''; for ($i = 0; $i < $n; $i++) { $s .= $c; } return $s; }

// what a glibc heap chunk has in front of its data: a size word that passes for a reference count, a length below the capacity
$m = fh_malloc(128);
$at = ptr_to_int($m);
$fill = function () use ($at): void {
    poke_i64(int_to_ptr($at), 0, 0x1122334455667788);
    poke_i64(int_to_ptr($at + 8), 0, 0x55);
    poke_i64(int_to_ptr($at + 16), 0, 0);
    poke_i64(int_to_ptr($at + 24), 0, 0x31);
    poke_i64(int_to_ptr($at + 32), 0, 0x636261);
};
$see = fn(): string => dechex(peek_i64(int_to_ptr($at), 0));

$fill();
$p = int_to_ptr($at + 32);
echo fh_strnlen($p, 8), ' ', $see(), "\n";
$fill();
echo fh_strnlen($at + 32, 8), ' ', $see(), "\n";

// one argument C memory, the other a string C writes into: only the string is forgotten
$fill();
$s = made(6, 'a');
echo mb_check_encoding($s, 'UTF-8') ? 'v' : '-', fh_strncmp($p, 'abc', 3), ' ', $see(), "\n";
poke_i64(int_to_ptr($at + 32), 0, 0xFF);
fh_memcpy($s, $p, 1);
echo mb_check_encoding($s, 'UTF-8') ? 'v' : '-', ' ', $see(), "\n";

fh_free($m);
