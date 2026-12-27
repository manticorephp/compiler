<?php
class B {
    private array $p = [1, 2]; public ?array $q = [3]; protected iterable $it = [7, 8]; public int $i = 5;
    public function g(string $n): void {
        foreach ($this->$n as &$v) { $v++; } unset($v); var_dump($this->$n);
        foreach ($this->$n as &$v) { $v++; if ($v > 3) break; } $v = 50; var_dump($this->$n);
    }
}
class C extends B { public array $own = [9]; private array $p = [100]; }
(new B)->g('p'); (new B)->g('q'); (new C)->g('it'); (new C)->g('p'); (new C)->g('own');
