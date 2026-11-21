<?php
// A probe read (isset / empty / ??) of a missing key, at any level, reads null and never raises.
function viaEmpty(array $v): string { if (empty($v[$k = 'key'])) { return 'empty:' . $k; } return 'set:' . $k; }
echo viaEmpty([]), ' ', viaEmpty(['key' => 1]), "\n";
$nested = ['u' => ['name' => 'bob']];
echo ($nested['v']['name'] ?? 'anon'), ' ', ($nested['u']['name'] ?? 'anon'), "\n";
$ints = [[1, 2], [3]];
echo ($ints[5][0] ?? -1), ' ', ($ints[1][0] ?? -1), ' ', ($ints[1][4] ?? -1), "\n";
$m = ['x' => 1];
$m['w'] ??= 'added';
echo $m['w'], "\n";
$f = ['a' => [1.5]];
echo ($f['b'][0] ?? 2.5), "\n";
function deep(array $t): string { return isset($t['a']['b']['c']) ? 'y' : 'n'; }
echo deep(['a' => ['b' => ['c' => 1]]]), deep(['a' => []]), deep([]), "\n";
