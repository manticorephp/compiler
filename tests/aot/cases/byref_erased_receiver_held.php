<?php
// The object behind an erased element or property receiver outlives a call that writes its property by reference
class Q { public $p = "x"; public mixed $b = null; public array $a = []; }
function f(mixed &$x, array &$rs): void { unset($rs[0]); $k = [new Q, new Q]; $x = str_repeat("a", 40); echo $k[0]->p, $k[1]->p, "\n"; }
function g(mixed &$x, Q $a): void { $a->b = null; $k = [new Q, new Q]; $x = str_repeat("a", 40); echo $k[0]->p, $k[1]->p, "\n"; }
function arr(array &$x, Q $q): void { unset($q->a); $x = [7, 8]; }
function one(): void { $rs = [new Q]; f($rs[0]->p, $rs); $a = new Q; $a->b = new Q; g($a->b->p, $a); }
one(); one();
for ($i = 0; $i < 2000; $i++) { $q = new Q; $q->a = [$i, 2]; $r = &$q->a; unset($r); arr($q->a, $q); $k = [str_repeat("b", 40), [str_repeat("c", 40)]]; }
echo "ok\n";
