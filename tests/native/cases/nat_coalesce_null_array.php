<?php
final class C {
    /** @var array<string, array<string, string>> */
    public array $propHooks = ['p' => ['get' => 'g']];
}
final class T {
    /** @var array<string, C> */
    public array $classes = [];
    /** @return string[]|null */
    public function concreteOf(int $t): ?array { return $t > 0 ? ['a', 'b'] : null; }
}
final class U {
    public function __construct(public T $ct) {}
    public function n(int $t): int { $c = 0; foreach ($this->ct->concreteOf($t) ?? [] as $k) { $c++; } return $c; }
    public function h(string $cls, string $p): string { $hk = $this->ct->classes[$cls]->propHooks[$p] ?? null; return $hk === null ? '-' : $hk['get']; }
}
$t = new T(); $t->classes['X'] = new C();
$u = new U($t);
echo $u->n(1), $u->n(0), $u->h('X', 'p'), $u->h('X', 'q'), "\n";
/** @var array<string, int[]> $m */
$m = ['e' => [], 'f' => [1]];
$x = $m['e'] ?? null; $y = $m['z'] ?? null; $z = $m['f'] ?? null;
var_dump($x === null, $y === null, $z === null, count($z ?? []));
