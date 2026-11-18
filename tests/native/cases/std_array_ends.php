<?php
// array_pop / array_shift / array_unshift / array_key_first / array_key_last: php's results, re-indexing and
// next-index bookkeeping
$a = [1, 2, 3];
var_dump(array_pop($a), $a);
$a[] = 9;
var_dump($a);
$h = [5 => "a", 2 => "b"];
var_dump(array_pop($h));
$h[] = "c";
var_dump($h);
$g = [0, 1, 2];
unset($g[2]);
array_pop($g);
$g[] = "x";
var_dump($g);
$s = ["a", "b", "k" => "v", 7 => "c"];
var_dump(array_shift($s), $s);
$s[] = "d";
var_dump($s);
$u = [3 => "x", "k" => "y"];
var_dump(array_unshift($u, "p", "q"), $u);
$e = [];
var_dump(array_key_first($e), array_key_last($e));
$f = [1];
array_pop($f);
var_dump(array_pop($f), array_shift($f), $f);
$m = ["p" => 1, 9 => 2, "q" => 3];
var_dump(array_key_first($m), array_key_last($m));
$strs = ["x" . 1, "y" . 2];
$p = array_pop($strs);
$q = array_shift($strs);
echo $p, $q, count($strs), "\n";
