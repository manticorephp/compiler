<?php
final class P { public function __construct(public string $n) {} }
final class F {
    /** @var P[] */
    public array $params;
    public function names(): string { $s = ''; foreach ($this->params ?? [] as $p) { $s .= $p->n; } return $s; }
}
$f = new F();
echo '[', $f->names(), "]\n";
$f->params = [new P('a'), new P('b')];
echo '[', $f->names(), "]\n";
final class Op { public function __construct(public string $op) {} }
final class B {
    /** @param Op[] $ops */
    public function __construct(public array $ops) {}
}
final class Fn_ {
    /** @param B[] $blocks */
    public function __construct(public array $blocks) {}
}
function nextOp(B $b, int $i): string { return $b->ops[$i + 1]->op ?? '-'; }
function entry(Fn_ $f): int { return \count($f->blocks[0]->ops ?? []); }
$b = new B([new Op('add'), new Op('chkexc')]);
echo nextOp($b, 0), nextOp($b, 1), entry(new Fn_([$b])), entry(new Fn_([])), "\n";
