<?php
// C may write into a string it is handed: after an FFI call its header no longer remembers "valid UTF-8", "ASCII only" or the hash.
// Not difftestable (binds C symbols): the expected output is written by hand.

#[\Ffi\Library('c'), \Ffi\Symbol('memset')]
function fb_memset(string $s, #[\Ffi\CType('int')] int $c, #[\Ffi\CType('size_t')] int $n): \Ffi\Ptr {}
#[\Ffi\Library('c'), \Ffi\Symbol('bzero')]
function fb_bzero(string $s, #[\Ffi\CType('size_t')] int $n): void {}
#[\Ffi\Library('c'), \Ffi\Symbol('snprintf'), \Ffi\Variadic(3), \Ffi\CType('int')]
function fb_snprintf(string $s, #[\Ffi\CType('size_t')] int $n, string $fmt, #[\Ffi\CType('int')] int $a): int { return -1; }

function look(string $s): string
{
    $o = (mb_check_encoding($s, 'UTF-8') ? 'v' : '-') . mb_strlen($s) . (preg_match('/^.*$/su', $s) === 1 ? 'v' : '-');
    return $o . (mb_check_encoding($s, 'UTF-8') ? 'v' : '-');
}

function made(int $n, string $c): string { $s = ''; for ($i = 0; $i < $n; $i++) { $s .= $c; } return $s; }

/** @param array<string, int> $m */
function at(array $m, string $k): int { return $m[$k] ?? -1; }

$m = ['aaaaaa' => 1, 'zzaaaa' => 2];
$s = made(6, 'a');
echo look($s), at($m, $s), "\n";
fb_memset($s, 0x7A, 2);
echo look($s), at($m, $s), "\n";
fb_memset($s, 0xFF, 2);
echo look($s), at($m, $s), "\n";

$s = made(6, 'é');
echo look($s), "\n";
fb_bzero($s, 1);
echo look($s), "\n";

$s = made(40, 'a');
echo look($s), "\n";
fb_snprintf($s, 8, "%d\xFF", 12);
echo look($s), "\n";

// through a dynamic call and a closure
$f = 'fb_memset';
$s = made(6, 'b');
echo look($s), "\n";
$f($s, 0xFF, 1);
echo look($s), "\n";
$g = fn(string $x) => fb_memset($x, 0xFE, 1);
$s = made(6, 'c');
echo look($s), "\n";
$g($s);
echo look($s), "\n";

// through an untyped parameter, a nullable one, call_user_func and a first-class callable
function viaMixed(mixed $x): void { fb_memset($x, 0xFD, 1); }
function viaNullable(?string $x): void { if ($x !== null) { fb_memset($x, 0xFC, 1); } }
$s = made(6, 'd');
echo look($s), "\n";
viaMixed($s);
echo look($s), "\n";
$s = made(6, 'e');
echo look($s), "\n";
viaNullable($s);
echo look($s), "\n";
$s = made(6, 'f');
echo look($s), "\n";
call_user_func('fb_memset', $s, 0xFB, 1);
echo look($s), "\n";
$h = fb_memset(...);
$s = made(6, 'g');
echo look($s), "\n";
$h($s, 0xFA, 1);
echo look($s), "\n";
