<?php
// A name the static class does not declare, but the receiver's runtime subclass
// does, reads that declared slot. Its __get answers only genuinely undeclared names.
// With neither a slot, __get nor a bag, a plain read throws (php warns); ??, isset and empty stay silent.
abstract class Base { public int $w = 0; }
final class Child extends Base {
    public int $x = 7;
    public function __get(string $k): mixed { return 'magic:' . $k; }
}
final class Plain extends Base {}
final class Lone {}
function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
function typed(Base $b): void {
    try { var_dump($b->x); } catch (Error $e) { echo $e->getMessage(), "\n"; }
}
function erased(mixed $o, string $n): void {
    try { var_dump($o->zz); } catch (Error $e) { echo $e->getMessage(), "\n"; }
    try { var_dump($o->$n); } catch (Error $e) { echo $e->getMessage(), "\n"; }
    var_dump($o->zz ?? 1, isset($o->zz), empty($o->zz), $o->$n ?? 2, isset($o->$n), empty($o->$n));
}
$objs = [new Child(), new Plain()];
$x = name('x', $argc);
$zz = name('zz', $argc);
var_dump($objs[0]->$x);
var_dump($objs[0]->$zz);
try { var_dump($objs[1]->$zz); } catch (Error $e) { echo $e->getMessage(), "\n"; }
$u = $argc > 0 ? new Child() : new Plain();
var_dump($u->$x);
$p = new Plain();
try { var_dump($p->zz); } catch (Error $e) { echo $e->getMessage(), "\n"; }
try { var_dump($p->$zz); } catch (Error $e) { echo $e->getMessage(), "\n"; }
var_dump($p->zz ?? 4, $p->$zz ?? 5, isset($p->zz), isset($p->$zz), empty($p->zz), empty($p->$zz));
$l = new Lone();
try { var_dump($l->zz); } catch (Error $e) { echo $e->getMessage(), "\n"; }
try { var_dump($l->$zz); } catch (Error $e) { echo $e->getMessage(), "\n"; }
erased($p, $zz);
erased($l, $zz);
typed($p);
typed(new Child());
