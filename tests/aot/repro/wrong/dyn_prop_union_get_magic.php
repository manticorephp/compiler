<?php
// A dynamic-name read on a class-union receiver answers 0.0 for a class whose __get answers the name (not __get's value).
// issue: #874
abstract class Base { public int $w = 0; }
final class A extends Base { public int $w = 3; }
final class M extends Base { public function __get(string $k): mixed { return 'magic:' . $k; } }
function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
$objs = [new A(), new M()];
$k = name('zz', $argc);
var_dump($objs[1]->$k);
