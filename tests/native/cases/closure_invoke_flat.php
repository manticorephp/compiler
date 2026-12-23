<?php
// 100k closures built, called and dropped, through every kind of holder and
// with throwing bodies and arguments, stay flat.
class P { public $c = null; public array $a = []; }
function boom(): int { throw new Exception('arg'); }
function id($x) { return $x; }
function mk(string $s): Closure { $r = 1; return function ($x) use ($s, &$r) { $r++; if ($x > 0) { throw new Exception($s . $x); } return strlen($s . $x); }; }
function rr(string $s): Closure { $v = $s . 'v'; return function &() use (&$v) { return $v; }; }
function one(int $i, P $p): int {
    $s = str_repeat('s', 200) . $i;
    $n = 0;
    $p->c = mk($s); $n += ($p->c)(0);
    $p->a = [mk($s)]; $n += $p->a[0](id(0));
    $f = mk($s); $n += $f(0) + call_user_func($f, 0) + call_user_func_array($f, [0]) + $f(...[0]);
    $n += mk($s)(0);
    foreach ([mk($s), $f] as $q) { try { $q(1); } catch (Exception $e) { $n++; } }
    try { $f(boom()); } catch (Exception $e) { $n++; }
    try { $p->a[0](id(boom())); } catch (Exception $e) { $n++; }
    try { mk($s)(boom()); } catch (Exception $e) { $n++; }
    $b = rr($s); $n += strlen($b());
    $x = $b(); $x .= 'w'; $n += strlen($x) + strlen(rr($s)());
    return $n;
}
$p = new P;
$t = 0;
for ($i = 0; $i < 1000; $i++) { $t += one($i, $p); }
$m = memory_get_peak_usage();
for ($i = 0; $i < 100000; $i++) { $t += one($i, $p); }
echo $t, ' ', memory_get_peak_usage() - $m < 8000000 ? 'flat' : 'leak', "\n";
