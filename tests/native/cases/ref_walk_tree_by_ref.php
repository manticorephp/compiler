<?php
// Walking a tree down by reference (`$n = &$n[$k]`) rebinds a reference at run time and vivifies each level.
function ins(array $p): mixed { $tree = []; $n = &$tree; foreach ($p as $k) { $n = &$n[$k]; } $n = 1; unset($n); return $tree; }
function two(): void { $t = []; $n = &$t; $n = &$n["a"]; $n = &$n["b"]; $n = 1; var_export($t); echo "\n"; }
var_export(ins(["a","b","c"])); echo "\n";
var_export(ins([])); echo "\n";
var_export(ins([3, 0, 7])); echo "\n";
two();
