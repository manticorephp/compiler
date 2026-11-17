<?php
// Objects as parameters, return values and locals; aliases share one object; temp objects.
final class Vec
{
    public function __construct(public float $x, public float $y) {}
    public function add(Vec $o): Vec { return new Vec($this->x + $o->x, $this->y + $o->y); }
    public function scale(float $k): Vec { return new Vec($this->x * $k, $this->y * $k); }
    public function dot(Vec $o): float { return $this->x * $o->x + $this->y * $o->y; }
    public function str(): string { return "(" . $this->x . ", " . $this->y . ")"; }
}

function mk(float $x): Vec { return new Vec($x, $x + 1); }
function pick(Vec $a, Vec $b, bool $first): Vec { return $first ? $a : $b; }
function bump(Vec $v): void { $v->x = $v->x + 100; }

$a = new Vec(1, 2);
$b = mk(3);
echo $a->add($b)->str(), "\n";
echo $a->add($b)->scale(0.5)->dot(new Vec(2, 2)), "\n";
echo (new Vec(7, 8))->str(), " ", mk(9)->x, " ", mk(9)->str(), "\n";
$c = $a;
$c->y = 20;
echo $a->str(), " ", $c->str(), "\n";
bump($a);
echo $c->str(), "\n";
$a = new Vec(0, 0);
echo $a->str(), " ", $c->str(), "\n";
$d = pick($a, $b, false);
echo $d->str(), " ", $d === $b ? "same" : "diff", " ", $d !== $a ? "ne" : "eq", "\n";
$s = $b->str();
$t = $s;
$s = "x";
echo $t, " ", $s, "\n";
