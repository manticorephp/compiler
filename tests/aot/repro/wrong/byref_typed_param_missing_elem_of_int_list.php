<?php
// A missing element of an int list passed to a typed by-reference parameter (`inc(int &$n)` with `inc($m[3])`, `$m = [1]`) is vivified and written instead of raising php's TypeError for null.
// issue: #839
function inc(int &$n): void { $n++; }
$m = [1];
inc($m[0]);
try { inc($m[3]); } catch (TypeError $e) { echo "TypeError\n"; }
echo json_encode($m), "\n";
