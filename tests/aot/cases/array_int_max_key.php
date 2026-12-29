<?php
// PHP_INT_MAX as a key: next_int cannot pass it, so the "new key" fast path must not append it twice.
$m = PHP_INT_MAX;
$a = ['s' => [1]];
$a[$m]['x'] = 1;
$a[$m]['y'] = 2;
$a['9223372036854775807']['z'] = 3;
var_dump(count($a));
echo json_encode($a), "\n";
$a = [];
$b = [];
$b[$m] = 1;
$b[$m] = 2;
var_dump(count($b), $b[$m], isset($b[$m]));
unset($b[$m]);
var_dump(count($b));
$b[] = 3;
echo json_encode($b), "\n";
$d = [$m => 'a', $m => 'b'];
echo json_encode($d), "\n";
$e = [$m - 1 => 'a'];
$e[] = 'b';
$e[$m] = 'c';
echo json_encode($e), "\n";
$h = ['k' => 0, 5 => 1];
$h[] = 2;
$h[] = 3;
echo json_encode($h), "\n";
// the nested arrays of the duplicate entries were one block, freed twice
for ($r = 0; $r < 3; $r++) {
    /** @var array<string, array<string, bool>> $n */
    $n = [];
    for ($i = 0; $i < 20; $i++) {
        $n['9223372036854775807']['k' . $i] = true;
        $n['k' . $i]['x'] = true;
    }
    echo count($n), ' ', count($n['9223372036854775807']), "\n";
}
