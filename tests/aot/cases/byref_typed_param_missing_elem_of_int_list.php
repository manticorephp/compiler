<?php
// A missing element of an int list passed to a typed by-reference parameter (`inc(int &$n)` with `inc($m[3])`, `$m = [1]`) is vivified and written instead of raising php's TypeError for null.
function inc(int &$n): void { $n++; }
$m = [1];
inc($m[0]);
try { inc($m[3]); } catch (TypeError $e) { echo "TypeError\n"; }
echo json_encode($m), "\n";
// an untyped by-ref param vivifies a cell array's missing key as null (was float 0.0 on LLVM)
function f(&$x) {}
$q = [1, 'a'];
f($q[5]); f($q['k']);
var_dump($q[5], $q['k']);
