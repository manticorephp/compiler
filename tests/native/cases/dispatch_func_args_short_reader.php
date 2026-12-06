<?php
// A dispatched call with surplus arguments hands each func_get_args() reader every argument, whatever its arity
class P { public function m($a) { return 'p' . $a; } }
class Q extends P { public function m($a, $b = 0) { return 'q:' . implode(',', func_get_args()); } }
class R extends P { public function m($a) { return 'r' . func_num_args() . ':' . implode(',', func_get_args()); } }
class S extends P { public function m($a) { return 's' . $a; } }
function tag(string $s): string { echo "[$s]"; return $s; }
function f(P $o, int $i) { return $o->m($i, tag('b'), tag('c'), 4); }
foreach ([new P(), new Q(), new R(), new S()] as $i => $o) { echo f($o, $i), "\n"; }
