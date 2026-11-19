<?php
// Property references (M6.8): a by-ref argument of a property passes its slot (typed or not), `$r = &$o->p` and
// `[&$o->p]` promote an untyped slot to a REF cell, writes through any holder reach the property, a store into the
// property stores through, clone shares the reference (php: a reference survives clone), unset of the holder keeps it.
class O { public $v = 1; public int $n = 0; public $list = []; }
function inc(&$x): void { $x++; }
function incI(int &$x): void { $x++; }
function setv(&$x, $v): void { $x = $v; }
function keep(array &$bag, &$v): void { $bag[] = &$v; }
function args(): string {
    $o = new O;
    inc($o->v);
    incI($o->n);
    setv($o->v, "s");
    return $o->v . " " . $o->n;
}
function bind(): string {
    $o = new O;
    $r = &$o->v;
    $r = 10;
    $r = "10x";
    $z = [&$o->v];
    $z[0] .= "y";
    $o->v .= "z";
    $c = clone $o;
    $c->v = "shared";
    $out = $o->v . " " . $z[0];
    unset($r, $z);
    $c->v = "solo";
    return $out . " | " . $o->v . " " . $c->v;
}
function kept(): string {
    $o = new O;
    $bag = [];
    keep($bag, $o->v);
    $bag[0] = "via bag";
    return $o->v;
}
function rebindProp(): string {
    $o = new O;
    $x = "a";
    $y = "c";
    $o->v = &$x;
    $x = "b";
    $out = $o->v;
    $o->v = &$y;
    $y = "d";
    $x = "x";
    return $out . $o->v;
}
function listProp(): string {
    $o = new O;
    $r = &$o->list;
    $r = [1];
    $o->list[] = 2;
    $r = [7, $o->list[1]];
    return implode(",", $o->list);
}
echo args(), "\n", bind(), "\n", kept(), "\n", rebindProp(), "\n", listProp(), "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $t = args() . bind() . kept() . rebindProp() . listProp();
}
echo $t, "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
