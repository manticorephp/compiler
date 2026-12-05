<?php
// References to typed properties whose union holds false / true / iterable arms, DNF types, `false` alone and mixed: php's checks and coercion order, messages in php's display.
interface I {} interface J {}
class K implements I, J {} class L implements I {}
class A {
    public int|false $a = 0;
    public string|true|null $b = null;
    public iterable $c = [];
    public mixed $d = 1;
    public (I&J)|null $e = null;
    public (I&J)|int $f = 0;
    public false $g = false;
    public ?iterable $h = null;
}
function show(string $p, mixed $v): void { echo $p, ' ok ', is_object($v) ? get_class($v) : var_export($v, true), "\n"; }
$o = new A;
foreach (["5", true, false, null, "x", [], 7] as $v) {
    try { $r = &$o->a; $r = $v; show('a', $o->a); } catch (TypeError $e) { echo 'a ', $e->getMessage(), "\n"; } unset($r);
}
foreach ([true, false, 3, null, [], "s"] as $v) {
    try { $r = &$o->b; $r = $v; show('b', $o->b); } catch (TypeError $e) { echo 'b ', $e->getMessage(), "\n"; } unset($r);
}
foreach ([[1], new ArrayIterator([]), 1, null] as $v) {
    try { $r = &$o->c; $r = $v; show('c', $o->c); } catch (TypeError $e) { echo 'c ', $e->getMessage(), "\n"; } unset($r);
}
foreach ([1, "s", null, [2]] as $v) {
    try { $r = &$o->d; $r = $v; show('d', $o->d); } catch (TypeError $e) { echo 'd ', $e->getMessage(), "\n"; } unset($r);
}
foreach ([new K, new L, null, 1] as $v) {
    try { $r = &$o->e; $r = $v; show('e', $o->e); } catch (TypeError $e) { echo 'e ', $e->getMessage(), "\n"; } unset($r);
}
foreach ([new K, new L, "7", 2.0, null] as $v) {
    try { $r = &$o->f; $r = $v; show('f', $o->f); } catch (TypeError $e) { echo 'f ', $e->getMessage(), "\n"; } unset($r);
}
foreach ([false, true, 0] as $v) {
    try { $r = &$o->g; $r = $v; show('g', $o->g); } catch (TypeError $e) { echo 'g ', $e->getMessage(), "\n"; } unset($r);
}
foreach ([null, [], 1, new ArrayIterator([1])] as $v) {
    try { $r = &$o->h; $r = $v; show('h', $o->h); } catch (TypeError $e) { echo 'h ', $e->getMessage(), "\n"; } unset($r);
}
