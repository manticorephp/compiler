<?php
// LLVM: end()/next() of a cell element (end($m[1]) of a reused preg_match_all out array) reads the wrong element.
// issue: #861
function f(string $s): string {
    preg_match_all('/(.)/', "abc", $m);
    $t = array_flip($m[1]);
    $out = '';
    if (preg_match('/(.)/', $s, $m, 0, 1)) { $out .= $m[1]; }
    preg_match_all('/(.)/', $s, $m);
    $copy = $m[1];
    $out .= isset($t[end($m[1])]) ? 'T' : 'F';
    $out .= current($m[1]) . current($copy) . key($m[1]) . reset($m[1]) . next($m[1]) . end($m[0]) . prev($m[0]);
    return $out;
}
echo f("xyc"), "\n";
$n = 0;
for ($i = 0; $i < 20000; $i++) { $n += strlen(f("xyc")); }
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 20000; $i++) { $n += strlen(f("xyc")); }
echo $n, ' ', memory_get_peak_usage() - $m0 < 100000 ? "flat" : "grows", "\n";
