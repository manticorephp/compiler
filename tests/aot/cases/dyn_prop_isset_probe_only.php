<?php
// isset() on a dynamic name answers from __isset alone; `??` goes on to read __get.
abstract class Base { public int $w = 0; }
final class N extends Base {
    public function __get(string $k): mixed { echo "GET\n"; return null; }
    public function __isset(string $k): bool { return true; }
}
final class A extends Base {}
function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
$objs = [new N(), new A()];
$k = name('zz', $argc);
var_dump(isset($objs[0]->$k));
var_dump($objs[0]->$k ?? 'dflt');
