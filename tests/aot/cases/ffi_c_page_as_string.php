<?php
// A page-aligned mapping with nothing mapped before it, handed to a `string` parameter of an FFI binding: the call reads no header in front of it.
// Not difftestable (binds C symbols): the expected output is written by hand.

#[\Ffi\Library('c'), \Ffi\Symbol('mmap')]
function fm_mmap(int $at, #[\Ffi\CType('size_t')] int $n, #[\Ffi\CType('int')] int $prot, #[\Ffi\CType('int')] int $flags, #[\Ffi\CType('int')] int $fd, #[\Ffi\CType('off_t')] int $off): \Ffi\Ptr {}
#[\Ffi\Library('c'), \Ffi\Symbol('munmap'), \Ffi\CType('int')]
function fm_munmap(\Ffi\Ptr $p, #[\Ffi\CType('size_t')] int $n): int { return 0; }
#[\Ffi\Library('c'), \Ffi\Symbol('strnlen'), \Ffi\CType('size_t')]
function fm_strnlen(string $p, #[\Ffi\CType('size_t')] int $n): int { return 0; }

$page = 65536;
$m = fm_mmap(0, 2 * $page, 3, PHP_OS_FAMILY === 'Darwin' ? 0x1002 : 0x22, -1, 0);
$p = int_to_ptr(ptr_to_int($m) + $page);
poke_i64($p, 0, 0x636261);
echo fm_munmap($m, $page), "\n";
echo fm_strnlen($p, 8), "\n";
echo fm_strnlen(ptr_to_int($p), 8), "\n";
echo fm_munmap($p, $page), "\n";
