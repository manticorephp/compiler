<?php
// Element references of array properties (promoted to cell elements), by-ref arguments of a property of a property
// (the receiver held for the call), by-ref returns of a property / element slot.
function bump(int &$v) { $v += 100; }
function grow(string &$s) { $s .= "!"; }
class Store {
    public array $ints = [1, 2, 3];
    /** @var string[] */
    public array $names = ["a", "b"];
    public array $map = ["x" => 10];
    public int $n = 1;
    private array $data = [10, 20, 30];
    function &ref() { return $this->n; }
    function &elem(int $i) { return $this->data[$i]; }
    function sum(): int { return array_sum($this->data); }
}
class Holder { public Store $s; public Point $p; function __construct() { $this->s = new Store(); $this->p = new Point(); } }
class Point { public int $x = 1; public string $label = "p"; }
function &getX(Point $o) { return $o->x; }
/** @return string[] */
function &names(Store $s): array { return $s->names; }

$s = new Store();
bump($s->ints[1]);
$r = &$s->names[1];
$r = "Z";
$m = &$s->map["new"];
$m = 7;
echo json_encode([$s->ints, $s->names, $s->map]), "\n";
$h = new Holder();
bump($h->p->x);
grow($h->p->label);
bump($h->s->ints[0]);
echo $h->p->x, " ", $h->p->label, " ", $h->s->ints[0], "\n";
$x = &$s->ref();
$x = 41;
$x++;
echo $s->n, " ", $s->ref(), "\n";
$e = &$s->elem(1);
$e = 999;
echo $s->sum(), "\n";
$pt = new Point();
$g = &getX($pt);
$g = 5;
echo $pt->x, "\n";
try {
    $g = "nope";
} catch (TypeError $t) {
    echo $t->getMessage(), "\n";
}
$copy = names($s);
$copy[] = "c";
echo count($s->names), " ", count($copy), "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $o = new Holder();
    bump($o->p->x);
    grow($o->p->label);
    bump($o->s->ints[2]);
    $q = &$o->s->elem(0);
    $q = $i;
    $z = &getX($o->p);
    $z += 1;
    unset($q, $z);
}
echo $o->p->x, " ", $o->p->label, " ", $o->s->ints[2], " ", $o->s->sum(), "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
