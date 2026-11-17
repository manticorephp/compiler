<?php
class Base {
    public int $a;
    public string $s = "s";
    public function __construct(bool $init) { if ($init) { $this->a = 5; } }
}
final class Sub extends Base {}
$p = new Base(true);
echo $p->a, $p->s, "\n";
$q = new Sub(false);
echo $q->s, "\n";
$q->a = 3;
echo $q->a, "\n";
$r = new Sub(false);
echo $r->a, "\n";
