<?php
// A declared public slot answers a quiet dynamic-name read before __isset/__get.
abstract class Base { public int $w = 0; }
final class S extends Base {
    public $x = null;
    public function __get($k) { echo "GET\n"; return 'magic'; }
    public function __isset($k) { echo "ISSET\n"; return true; }
}
final class P extends Base { public $x = 7; }
function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
$objs = [new S(), new P()];
$k = name('x', $argc);
var_dump(isset($objs[0]->$k));
var_dump($objs[0]->$k ?? 'dflt');
var_dump(isset($objs[1]->$k));
var_dump($objs[1]->$k ?? 'dflt');
