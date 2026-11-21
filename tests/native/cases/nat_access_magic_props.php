<?php
// Writes to private / protected properties from outside raise php's Error; with __get / __set an inaccessible property goes through them.
class A {
    private int $p = 1;
    protected int $q = 2;
    public function readP(): int { return $this->p; }
    public function writeP(int $v): void { $this->p = $v; }
}
class B extends A {
    public function writeQ(int $v): void { $this->q = $v; }
}
class M {
    private int $hidden = 5;
    protected string $prot = 'x';
    public function __get($n) { return strlen($n); }
    public function __set($n, $v) { echo "set:$n=$v\n"; }
    public function own(): string { return $this->hidden . $this->prot; }
}
$a = new A; $b = new B;
try { $a->p = 9; echo "no\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $b->q = 9; echo "no\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo $a->readP(), "\n";
$a->writeP(7); $b->writeQ(8);
echo $a->readP(), "\n";
$m = new M;
echo $m->hidden, ' ', $m->prot, "\n";
$m->hidden = 1;
$m->prot = 'y';
echo $m->own(), "\n";
