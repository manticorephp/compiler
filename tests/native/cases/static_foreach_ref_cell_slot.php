<?php
// A `static` / `global` name a by-ref foreach binds reads in the element's representation, before the loop too.
/** @param int[] $r */ function f(array $r) { static $v = 1; echo $v, ";"; foreach ($r as &$v) { } echo $v, "\n"; }
f([]); f([]);
/** @param string[] $r */ function g(array $r) { static $s = "a"; echo $s, ";"; foreach ($r as &$s) { } echo $s, "\n"; }
g([]); g([]);
/** @param int[] $r */ function h(array $r) { global $w; echo $w, ";"; foreach ($r as &$w) { } echo $w, "\n"; }
$w = 3; h([]); h([]);
/** @param int[] $r */ function k(array $r) { static $v = 1; echo $v, ";"; foreach ($r as &$v) { $v++; } echo $v, "\n"; }
k([]); k([7]); k([]);
/** @param string[] $r */ function m(array $r) { static $x; var_dump($x); foreach ($r as &$x) { } var_dump($x); }
m([]); m(["q"]); m([]);
/** @param int[] $r */ function n(array $r) { static $y = "s"; echo $y, ";"; foreach ($r as &$y) { } echo $y, "\n"; }
n([]); n([4]); n([]);
/** @param int[] $r */ function p(array $r) { global $z; echo $z, ";"; foreach ($r as &$z) { } echo $z, "\n"; }
$z = "zz"; p([]); p([5]); p([]);
