<?php
// A by-value string or array param stored by reference in an array literal ($r = [&$a]) is released on every call.
function s(string $a) { $r = [&$a]; return $r[0][0]; }
function v(array $a) { $r = [&$a]; return count($r[0]); }
function spin(int $c) { for ($i = 0; $i < $c; $i++) { s(str_repeat("z", 4000)); v([str_repeat("z", 4000)]); } }
spin(200);
$m = memory_get_peak_usage();
spin(20000);
echo memory_get_peak_usage() - $m < 20000000 ? "flat" : "leak", "\n";
