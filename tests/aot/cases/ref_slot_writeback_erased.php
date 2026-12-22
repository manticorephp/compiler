<?php
// By-ref calls, array_push and sort over a property bound by reference, through an erased receiver, keep the binding.
class P { public $a; public $b; }
function mod(array &$x): void {}
function add(array &$x): void { $x[] = "added"; }
function bump(int &$i): void { $i += 2; }
function tail(string &$s): void { $s .= "!"; }
function wbErased($o): void {
    $x = [str_repeat("q", 8), str_repeat("r", 8)]; $o->a = &$x;
    for ($i = 0; $i < 3; $i++) { mod($o->a); $j = [str_repeat("j", 8), str_repeat("k", 8)]; }
    echo implode(",", $x), " | ", implode(",", $o->a), "\n";
    for ($i = 0; $i < 20; $i++) { array_push($o->a, str_repeat("p", 8)); mod($o->a); add($o->a); }
    sort($o->a); array_shift($o->a); array_unshift($o->a, "first"); array_pop($o->a);
    echo count($x), " ", count($o->a), " ", $x[0], " ", $o->a[1], "\n";
    $n = 1; $o->b = &$n; bump($o->b); bump($o->b); echo "$n {$o->b}\n";
    $t = str_repeat("s", 8); $o->b = &$t; tail($o->b); tail($o->b); echo "$t {$o->b}\n";
}
// bound through a typed receiver, written back through an erased one
function wbMixedBind(P $p): void {
    $x = [str_repeat("q", 8), str_repeat("r", 8)]; $p->a = &$x; wbOnly($p);
    echo implode(",", $x), "\n";
}
function wbOnly($o): void { for ($i = 0; $i < 3; $i++) { mod($o->a); add($o->a); $j = [str_repeat("j", 8)]; } }
wbErased(new P); wbMixedBind(new P);
