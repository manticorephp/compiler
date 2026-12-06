<?php
class B {
    private array $r;
    public function a(string $k): string { $c = $this->r[$k] ??= new \ReflectionClass($k); return $c->getName(); }
    public function c(string $k): string {
        $cr = null;
        if (isset($this->r[$k])) { $cr = $this->r[$k]; } else { $cr = class_exists($k) ? new \ReflectionClass($k) : false; }
        $this->r[$k] = $cr;
        return $cr ? 'obj' : 'false';
    }
}
$b = new B; echo $b->c('B'), $b->c('B'), $b->c('Nope'), "\n";
$b2 = new B; echo $b2->a('B'), "\n";
