<?php
class B {
    private array $r;
    private array $s;
    public function a(string $k): object { return $this->r[$k] ??= new \ArrayObject([$k]); }
    public function b(string $k): bool { return isset($this->s[$k]); }
    public function c(string $k): void { if (isset($this->s[$k])) { echo "set\n"; } $this->s[$k] = 1; }
}
$b = new B;
echo count($b->a('x')), "\n";
echo count($b->a('x')), "\n";
var_dump($b->b('q'));
$b->c('z'); $b->c('z');
