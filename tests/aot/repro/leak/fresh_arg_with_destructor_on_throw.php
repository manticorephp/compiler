<?php
// A fresh object argument whose class has a destructor is never released when the callee throws, on the LLVM backend.
// issue: #1047
class D { public string $s = ''; public function __destruct() { global $n; $n++; } }
function td(D $d): int { throw new \RuntimeException("x"); }
function drop(): int { try { td(new D); } catch (\RuntimeException $e) { return 1; } return 0; }
$n = 0;
drop();
drop();
echo $n, "\n";
