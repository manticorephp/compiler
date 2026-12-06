<?php
// unset() of an untyped declared property (literal and dynamic name), then re-assignment; Exception's untyped slots too
class Box {
    public $a = 1;
    public $b = 'x';
    protected $c = [1];
    public $o = null;
    function kill(string $n): void { unset($this->$n); }
    function killA(): void { unset($this->a); }
}
class MyEx extends Exception {
    function kill(string $n): void { unset($this->$n); }
    function set(string $n, $v): void { $this->$n = $v; }
}
$b = new Box;
$b->o = 3; $b->o = 'three';
$b->kill('a'); $b->a = 5; echo $b->a, "\n";
$b->kill('b'); $b->b = 'y'; echo $b->b, "\n";
$b->killA(); $b->a = 7; echo $b->a, "\n";
$b->kill('o'); var_dump(isset($b->o)); $b->o = [1, 2]; echo count($b->o), "\n";
$e = new MyEx('hi', 3);
$e->kill('code');
$e->kill('message');
$e->set('message', 'back'); $e->set('code', 11);
echo $e->getMessage(), $e->getCode(), "\n";
$f = new MyEx('again', 4);
echo $f->getMessage(), $f->getCode(), "\n";
