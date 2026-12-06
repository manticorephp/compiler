<?php
final class T {
    /** @return ?string[] */
    public function concreteOf(int $t): ?array { return $t > 0 ? ['a', 'b'] : null; }
}
final class U {
    public function __construct(public T $ct) {}
    public function n(int $t): int { $c = 0; foreach ($this->ct->concreteOf($t) ?? [] as $k) { $c++; } return $c; }
    public function m(int $t): string { $s = ''; foreach ($this->ct->concreteOf($t) ?? [] as $k) { $s .= $k; } return $s; }
}
$u = new U(new T());
echo $u->n(1), $u->n(0), $u->m(1), "\n";
