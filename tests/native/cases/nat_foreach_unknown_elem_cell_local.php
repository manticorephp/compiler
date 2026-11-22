<?php
abstract class N { /** @return N[] */ abstract public function children(): array; public function name(): string { return static::class; } }
final class L extends N { public function children(): array { return []; } }
final class B extends N {
    public array $stmts = [];
    public function children(): array { return $this->stmts; }
}
final class P extends N { public function __construct(public N $l, public N $r) {} public function children(): array { return [$this->l, $this->r]; } }
final class V {
    /** @var string[] */
    public array $seen = [];
    public function walk(N $n): void {
        $this->seen[] = $n->name();
        if ($n instanceof B) { foreach ($n->stmts as $c) { $this->seen[] = "s"; } }
        foreach ($n->children() as $c) { $this->walk($c); }
    }
}
$b = new B();
$b->stmts[] = new L();
$b->stmts[] = new P(new L(), new B());
$v = new V();
$v->walk($b);
echo implode(',', $v->seen), "\n";
