<?php
// native: `$o->p ?? d` through an erased receiver of a class with __isset / __get skips the __isset call (php: __isset first, __get only if true).
// issue: #885
// @native
class M { public function __isset($n) { echo "isset($n)\n"; return false; } public function __get($n) { echo "get($n)\n"; return 5; } }
class P { public $p = 1; }
function f(mixed $o): mixed { return $o->p ?? 'default'; }
echo f(new M), "\n", f(new P), "\n";
