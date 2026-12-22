<?php
// A throwing callee with a `string &` parameter bound to a mixed property leaves the property dangling.
// issue: #981
class O { public $m; }
function thr(string &$s): void { $s = str_repeat("y", 8); throw new Exception("x"); }
function f(O $o): void { $o->m = str_repeat("m", 8); try { thr($o->m); } catch (Exception $e) {} $k = str_repeat("k", 8); echo $o->m, "\n"; }
f(new O);
