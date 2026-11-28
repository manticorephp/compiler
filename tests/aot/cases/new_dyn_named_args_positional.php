<?php
// `new $c(b: 7)` binds named arguments positionally on the LLVM backend, and an unknown name is not rejected.
// issue: #833
class K { public function __construct(public int $a = 1, public int $b = 2) {} }
$k = $argc > 0 ? 'K' : 'X';
$o = new $k(b: 7);
echo $o->a, $o->b, "\n";
try { new $k(z: 7); } catch (Error $e) { echo $e->getMessage(), "\n"; }
