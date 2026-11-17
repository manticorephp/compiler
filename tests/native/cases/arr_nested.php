<?php
// Arrays of arrays: build, nested read / write, copy-on-write at every level, params and returns.
function grid(int $r, int $c): array {
    $g = [];
    for ($i = 0; $i < $r; $i++) { $row = []; for ($j = 0; $j < $c; $j++) { $row[] = $i * $c + $j; } $g[] = $row; }
    return $g;
}
function trace(array $g): int { $t = 0; for ($i = 0; $i < count($g); $i++) { $t += $g[$i][$i]; } return $t; }
function zeroDiag(array $g): array { for ($i = 0; $i < count($g); $i++) { $g[$i][$i] = 0; } return $g; }
function rowSums(array $g): string { $s = ""; foreach ($g as $row) { $t = 0; foreach ($row as $v) { $t += $v; } $s = $s . $t . " "; } return $s; }

$g = grid(4, 4);
echo trace($g), " ", $g[2][3], " ", count($g), " ", count($g[1]), "\n";
$z = zeroDiag($g);
echo trace($g), " ", trace($z), "\n";
$h = $g;
$h[1][1] = 99;
$h[3][] = 16;
echo $g[1][1], " ", $h[1][1], " ", count($g[3]), " ", count($h[3]), "\n";
echo rowSums($g), "| ", rowSums($h), "\n";
$names = [["ann", "bo"], ["cy"]];
$names[1][] = "dee" . "!";
$names[0][0] = "ANN";
$copy = $names;
$copy[0][1] = "BO";
echo $names[0][0], $names[0][1], $names[1][1], " ", $copy[0][0], $copy[0][1], "\n";
$m = ["a" => [1, 2], "b" => [3]];
$m["a"][] = 9;
$m["c"] = [7, 7];
$tot = 0;
foreach ($m as $key => $list) { foreach ($list as $v) { $tot += $v; } echo $key, count($list), " "; }
echo $tot, "\n";
$t = [[0], []];
$t[1][] = 5;
$t[0][] = 1;
echo count($t[0]), " ", $t[0][1], " ", $t[1][0], "\n";
