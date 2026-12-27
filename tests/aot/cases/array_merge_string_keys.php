<?php
// array_merge starting from a string-keyed first array: the result is independent of it, int keys renumber from 0
function show(array $a): void { var_export($a); echo "\n"; }
function m(int $n): array { $a = []; for ($i = 0; $i < $n; $i++) $a['k' . $i] = 'v' . $i; return $a; }
$d = m(3);
$r = array_merge($d, ['k1' => 'new', 'z' => 'Z']);
$r['k0'] = 'changed';
show($r);
show($d);
$s = array_merge($d);
$s['k2'] = 'x';
show($d);
show(array_merge($d, ['a', 'b'], [7 => 'c']));
$holes = ['x' => 1, 5 => 2];
unset($holes[5]);
show(array_merge($holes, [9 => 3]));
$gone = ['x' => 1, 'y' => 2, 'w' => 3];
unset($gone['y']);
show(array_merge($gone, ['q' => 4]));
show(array_merge([], $gone));
show(array_merge($gone, []));
show(array_merge(['l1', 'l2'], $gone));
show(array_merge([], [], m(2), m(4)));
$keep = m(8);
$before = memory_get_usage();
for ($i = 0; $i < 200000; $i++) {
    $t = array_merge($keep, ['extra' => (string)$i]);
}
echo count($t), ' ', $t['extra'], ' ', memory_get_usage() - $before < 8_000_000 ? 'flat' : 'grows', "\n";
show($keep);
