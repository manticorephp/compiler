<?php
// A foreach key in a variable a dynamic call may take by reference: it holds a count of its own, the array keeps its.
function up(mixed &$s): void { $s = \strtoupper((string)$s); }
/** @param array<string,int> $a */
function walk(array $a, callable $f): string {
    $o = '';
    foreach ($a as $k => $v) { $k = (string)$k; $o .= $k . $v; $f($k); $o .= $k; }
    return $o;
}
function walkAny(mixed $a, callable $f): string {
    $o = '';
    foreach ($a as $k => $v) { $o .= $k; $f($k); $o .= $k . $v; }
    return $o;
}
/** @param array<string,int> $a */
function walkRef(array $a, callable $f): string {
    $o = '';
    foreach ($a as $k => &$v) { $v++; $o .= $k; $f($k); $o .= $k . $v; }
    return $o;
}
$a = [];
for ($i = 0; $i < 3; $i++) { $a['key' . $i . $argc] = $i; }
$a[1 << 50] = 7;
$f = $argc > 5 ? 'strlen' : 'up';
for ($n = 0; $n < 4; $n++) {
    echo walk($a, $f), ' ', walkAny($a, $f), ' ', walkRef($a, $f), "\n";
    $x = [\str_repeat('z', 5), \str_repeat('y', 5), \str_repeat('x', 5), \str_repeat('w', 5)];
}
foreach ($a as $k => $v) { echo $k, '=', $v, ' '; }
echo isset($a['key1' . $argc]) ? 'yes' : 'no', "\n";
