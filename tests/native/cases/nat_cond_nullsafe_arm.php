<?php
final class T { public function __construct(public bool $s) {} public function isShape(): bool { return $this->s; } }
final class X {
    /** @var array<string, T> */
    public array $m = [];
    public function f(string $k): string {
        $t = $this->m[$k] ?? null;
        if ($t?->isShape()) { return "shape\n"; }
        return "no\n";
    }
}
$x = new X(); $x->m['a'] = new T(true); $x->m['b'] = new T(false);
echo $x->f('a'), $x->f('b'), $x->f('c');
