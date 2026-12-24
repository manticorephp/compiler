<?php
// A property of an erased receiver passed to a typed by-reference parameter.
class P { public $a; public $i; public $s; }
function add(array &$x): void { $x[] = "added"; }
function bump(int &$i): void { $i += 2; }
function tail(string &$s): void { $s .= "!"; }
function f($o): void {
    $o->a = [1]; add($o->a); add($o->a); echo implode(",", $o->a), "\n";
    $o->i = 1; bump($o->i); echo $o->i, "\n";
    $o->s = str_repeat("s", 3); tail($o->s); tail($o->s); echo $o->s, "\n";
    $x = ["q"]; $o->a = &$x; add($o->a); sort($o->a); echo implode(",", $x), " | ", implode(",", $o->a), "\n";
    $n = 1; $o->i = &$n; bump($o->i); echo "$n {$o->i}\n";
    $t = str_repeat("t", 3); $o->s = &$t; tail($o->s); echo "$t {$o->s}\n";
}
f(new P);
