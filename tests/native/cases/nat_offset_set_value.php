<?php
// The value of an assignment through offsetSet, and through an erased property that may be an ArrayAccess object.
class Box implements ArrayAccess {
    private array $d = [];
    public function offsetExists(mixed $o): bool { return isset($this->d[$o]); }
    public function offsetGet(mixed $o): mixed { return $this->d[$o]; }
    public function offsetSet(mixed $o, mixed $v): void { $this->d[$o] = $v; }
    public function offsetUnset(mixed $o): void { unset($this->d[$o]); }
}
$b = new Box();
var_dump($b[0] = 2.5);
var_dump(($b[1] = 3) + 1);
$k = 2; $v = 7;
var_dump($b[$k] = $v, $b[2]);
class L { private $cache = [];
  public function f(string $n) { if (isset($this->cache[$n])) { return $this->cache[$n]; } $r = strtoupper($n); return $this->cache[$n] = $r; }
  public function h(int $i) { return $this->cache[] = $i * 2; } }
$l = new L;
var_dump($l->f('a'), $l->f('a'), $l->h(4), $l->h(5));
if ($argc > 5) { $o = new ArrayObject([]); }
