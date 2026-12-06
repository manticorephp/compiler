<?php
// `$r = $n->right` where only some subclasses declare `right` (boxed by the class switch) into a cell local: the local
// takes its own count, the node keeps its operand
abstract class N {}
final class IntC extends N { public function __construct(public int $value) {} }
final class Ld extends N { public function __construct(public string $name) {} }
final class Md extends N { public function __construct(public N $left, public N $right) {} }
final class Dv extends N { public function __construct(public N $left, public N $right) {} }
final class L {
    private function num(): int { return 7; }
    public function expr(N $n, bool $f): int {
        if ($f) {
            $r = $this->num();
            return $r + 1;
        }
        if ($n instanceof Md || $n instanceof Dv) {
            $r = $n->right;
            if (!($r instanceof IntC) || $r->value === 0) {
                return 1;
            }
            return 2;
        }
        return 0;
    }
}
$m = new Md(new Ld('a'), new Ld('b'));
$d = new Dv(new Ld('a'), new IntC(4));
$l = new L();
for ($k = 0; $k < 4; $k++) { echo $l->expr($m, false), $l->expr($d, false), $l->expr($m, true), "\n"; }
echo $m->right->name, $d->right->value, "\n";
