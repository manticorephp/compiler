<?php
// Rebinding or unsetting an array element that holds a reference drops the referenced value instead of the reference
function mk(int $n): array { return ['id' => $n, 's' => str_repeat('x', $n)]; }
function upd(array &$coll, array &$ptr, int $k): void { $ptr['p'] =& $coll[$k]; }

$result = [];
$result[] = mk(1);
$result[] = mk(2);
$ptr = [];
upd($result, $ptr, 0);
upd($result, $ptr, 1);
echo json_encode($result), "\n";

$a = [];
$a[] = mk(3);
$keep = [];
$keep['r'] =& $a[0];
unset($a[0]);
echo json_encode($keep), "\n";

$b = ['k' => mk(4)];
$h = [];
$h['r'] =& $b['k'];
$h['r'] =& $b['z'];
$b['k']['id'] = 40;
echo json_encode($b), "\n";
