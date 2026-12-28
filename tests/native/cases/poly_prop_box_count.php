<?php
// A property only some subclasses declare, boxed into a cell of an array literal: the box takes a count.
abstract class N { public int $k = 0; }
final class C extends N { public function __construct(public string $name) {} public function __destruct() { echo "~", $this->name, "\n"; } }
final class A extends N { public function __construct(public N $array) {} }
class L {
    /** @var array{0: N, 1: int}|null */
    private ?array $pf = null;
    public function go(N $n, int $z): void {
        $l = $n;
        if ($l instanceof A) {
            if ($z > 100) { $l = new A(new C('q')); }
            $this->pf = [$l->array, 9];
            $this->pf = null;
        }
    }
}
$a = new A(new C('n' . $argc));
$l = new L();
for ($i = 0; $i < 3; $i++) { $l->go($a, $i); }
echo "end\n";
