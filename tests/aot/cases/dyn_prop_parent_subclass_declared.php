<?php
// A name the static class does not declare, but the receiver's runtime subclass
// does, reads that declared slot. Its __get answers only genuinely undeclared names.
abstract class Base { public int $w = 0; }
final class Child extends Base {
    public int $x = 7;
    public function __get(string $k): mixed { return 'magic:' . $k; }
}
final class Plain extends Base {}
function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
$objs = [new Child(), new Plain()];
$x = name('x', $argc);
$zz = name('zz', $argc);
var_dump($objs[0]->$x);
var_dump($objs[0]->$zz);
var_dump($objs[1]->$zz);
$u = $argc > 0 ? new Child() : new Plain();
var_dump($u->$x);
