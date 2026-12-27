<?php
class A { public array $l = []; public $u = []; }
class S { public static array $s = []; }
function go(A $o, string $n, int $i): void { $o->$n = [str_repeat('a', 100) . $i, [str_repeat('b', 100) . $i]]; foreach ($o->$n as &$v) { if (is_string($v)) { $v .= 'z'; } else { $v[] = $i . 'w'; } } $v = 'last' . $i; unset($v); $c = clone $o; $c->$n = [];
 foreach ([str_repeat('q', 50) . $i, 'k'] as &$t) { $t .= $i; } $t = $i; }
$o = new A; for ($i = 0; $i < 2000; $i++) { go($o, 'l', $i); go($o, 'u', $i); }
$m = memory_get_peak_usage();
for ($i = 0; $i < 60000; $i++) { go($o, 'l', $i); go($o, 'u', $i); }
echo memory_get_peak_usage() - $m < 4000000 ? 'flat' : 'leak ' . (memory_get_peak_usage() - $m), "\n";
