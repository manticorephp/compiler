<?php
// unset of a nested element with a computed outer key, and through ArrayAccess objects at the outer level
class Bag implements ArrayAccess {
    public array $d = ['x' => 1, 'y' => 2];
    public function offsetExists(mixed $k): bool { echo "exists $k\n"; return isset($this->d[$k]); }
    public function offsetGet(mixed $k): mixed { echo "get $k\n"; return $this->d[$k]; }
    public function offsetSet(mixed $k, mixed $v): void { echo "set $k\n"; $this->d[$k] = $v; }
    public function offsetUnset(mixed $k): void { echo "unset $k\n"; unset($this->d[$k]); }
}
function k(string $s): string { echo "key $s\n"; return $s; }
function run(int $w): void
{
    $c = $w ? ['a' => ['b' => 1, 'c' => 2], 'o' => new Bag()] : 5;
    unset($c[k('a')]['b']);
    var_dump($c === 5 ? 5 : $c['a']);
    unset($c[k('zz')]['b']);
    if ($w) {
        unset($c['o']['x']);
        unset($c[k('o')][k('y')]);
        var_dump($c['o']->d);
    }
}
run(1);
try { run(0); } catch (Error $e) { echo $e->getMessage(), "\n"; }
class Inner implements ArrayAccess {
    public function offsetExists(mixed $o): bool { echo "inner exists\n"; return true; }
    public function offsetGet(mixed $o): mixed { return 'v'; }
    public function offsetSet(mixed $o, mixed $v): void {}
    public function offsetUnset(mixed $o): void { echo "inner unset $o\n"; }
}
class Outer implements ArrayAccess {
    public Inner $in;
    public function __construct() { $this->in = new Inner(); }
    public function offsetExists(mixed $o): bool { echo "outer exists\n"; return true; }
    public function offsetGet(mixed $o): mixed { echo "outer get $o\n"; return $this->in; }
    public function offsetSet(mixed $o, mixed $v): void {}
    public function offsetUnset(mixed $o): void {}
}
function viaObj($n): void { unset($n[1][k('i')]); }
viaObj(new Outer());
viaObj(null);
try { viaObj(5); } catch (Error $e) { echo $e->getMessage(), "\n"; }
