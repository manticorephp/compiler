<?php
function f(?array $a): void { foreach ([1, 2] as &$v) { $v++; echo $v; } $v = 4; foreach ($a ?? [7] as &$w) { $w++; echo $w; } $w = 3; echo "\n"; }
f(null); f([1]);
function g(array $a): void { foreach ($b = $a as &$v) { $v++; echo $v; } $v = 4; print_r($b); foreach ((array)$a as &$w) { $w++; echo $w; } $w = 3; print_r($a); }
g([1]);
class S { private static array $s = [3, 4]; public static array $t = ['k' => ['a']]; public static int $n = 1; static function all(string $n) { foreach (self::${$n} as &$v) { $v = 'z'; } unset($v); print_r(self::${$n}); } 
 static function k(string $n) { foreach (self::${$n}['k'] as &$v) { $v = 'z'; } unset($v); print_r(self::${$n}); }}
S::all('s'); S::k('t');
