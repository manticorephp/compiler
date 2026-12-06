<?php
// nested unset through erased ArrayAccess receivers: offsetGet chains, offsetUnset, the overloaded-element notice (thrown)
class Inner implements ArrayAccess {
    public function offsetExists(mixed $o): bool { return true; }
    public function offsetGet(mixed $o): mixed { echo "Inner get $o\n"; return 'v'; }
    public function offsetSet(mixed $o, mixed $v): void {}
    public function offsetUnset(mixed $o): void { echo "Inner unset $o\n"; }
}
class Outer implements ArrayAccess {
    public Inner $in;
    public array $arr = ['p' => ['q' => 1, 'r' => 2]];
    public function __construct() { $this->in = new Inner; }
    public function offsetExists(mixed $o): bool { return true; }
    public function offsetGet(mixed $o): mixed { echo "Outer get $o\n"; return $o === 'a' ? $this->arr : ($o === 'n' ? null : $this->in); }
    public function offsetSet(mixed $o, mixed $v): void {}
    public function offsetUnset(mixed $o): void { echo "Outer unset $o\n"; }
}
function t(callable $f) { try { $f(); echo "ok\n"; } catch (\Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; } }
function f($n) { unset($n[1][2]); }
function g($n) { unset($n[1][2][3]); }
function h($n, $k) { unset($n[$k]['q']); }
t(function () { f(new Outer); });
t(function () { g(new Outer); });
t(function () { h(new Outer, 'a'); });
t(function () { h(new Outer, 'n'); });
t(function () { f(['x', [1, 2, 3]]); });
t(function () { f([1 => new Inner]); });
t(function () { f(null); });
t(function () { f('str'); });
t(function () { f(5); });
$o = new Outer;
t(function () use ($o) { unset($o['z']['k']); });
t(function () use ($o) { unset($o['a']['q']); });
