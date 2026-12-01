<?php
// foreach over a `null|array` cell with Iterator classes in the program: the loop variables the front end typed from the
// array (an int key incremented, a string key concatenated) take the Iterator arm's mixed values too
function ints(?array $ps): array { $o = []; if ($ps === null) { $ps = ['x', 'y']; } foreach ($ps as $j => $p) { $o[$j++] = $p; $o[$j] = $p . '!'; } return $o; }
function strs(array $m, bool $reset): string {
    $out = '';
    if ($reset) { $m = null; $m = ['k' => 'v']; }
    foreach ($m as $name => $decl) { $out .= $name . '=' . $decl . ';'; }
    return $out;
}
$it = new ArrayIterator(['a' => 1, 'b' => 2]);
foreach ($it as $k => $v) { echo $k, $v; }
echo "\n";
var_dump(ints(null), ints(['p']), strs(['a' => 'b'], false), strs([], true));
