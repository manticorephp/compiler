<?php
// `+` over string, int and mixed keys: the left side wins, order is left then the new keys of the right
function base(int $n): array { $a = []; for ($i = 0; $i < $n; $i++) $a['k' . $i] = 'v' . $i; return $a; }
foreach ([0, 1, 3, 12] as $n) {
    $l = base($n);
    $r = base(10);
    $u = $l + $r;
    echo count($u), ' ', implode(',', array_keys($u)), ' ', implode(',', $u), "\n";
    $l += ['z' => 'zz', 'k0' => 'no'];
    echo implode(',', array_keys($l)), ' ', implode(',', $l), "\n";
}
$list = ['a', 'b'];
$u = $list + base(2) + [1 => 'x', 5 => 'y'];
var_export($u);
echo "\n";
$x = ['s' => 'S'] + ['a', 'b', '7' => 'c'];
var_export($x);
echo "\n";
