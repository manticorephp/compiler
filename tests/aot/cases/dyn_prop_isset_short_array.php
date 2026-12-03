<?php
// isset() on a dynamic name behind a missing array element is false, with no warning.
abstract class Base { public int $w = 0; }
final class M extends Base { public function __get(string $k): mixed { return 1; } }
final class A extends Base {}
function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
$objs = [new A(), new M()];
$k = name('zz', $argc);
var_dump(isset($objs[5]->$k));
var_dump(isset($objs[1]->$k));
