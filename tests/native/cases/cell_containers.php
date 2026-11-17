<?php
// vec[cell] / assoc[string, cell]: literals, reads, writes, foreach, copy-on-write, general cell keys, arrays and objects in cells, cell properties.
class Box { public mixed $v = null; public function __construct(mixed $v) { $this->v = $v; } }
function id(mixed $x): mixed { return $x; }
$m = [1, "a", 2.5, null, true];
foreach ($m as $k => $v) { echo $k, "=", $v, ";"; }
echo "\n", $m[1], count($m), "\n";
$m[] = 7;
$m[0] = $m[0] + 10;
$c = $m;
$c[1] = "changed";
echo $m[0], $m[1], $m[5], " ", $c[1], $c[0], "\n";
$a = ["x" => 1, "y" => "two"];
$a["z"] = 3.5;
$a["y"] = $a["y"] . "!";
foreach ($a as $k => $v) { echo $k, ":", $v, " "; }
echo "\n";
$keys = [];
$keys[id(3)] = "three";
$keys[id("k")] = "kay";
$keys[id(PHP_INT_MAX)] = "max";
$keys[id(true)] = "one";
$keys[id(2.7)] = "two";
$keys[id(null)] = "empty";
foreach ($keys as $kk => $kv) { echo "[", $kk, "]=", $kv, " "; }
echo "\n", $keys[3], $keys[1], $keys[""], $keys[PHP_INT_MAX], "\n";
$n = [[1, 2], "s", new Box(4)];
echo is_array($n[0]) ? "arr" : "no", is_string($n[1]) ? "str" : "no", is_array($n[2]) ? "arr" : "obj", "\n";
echo $n[2] === $n[2] ? "same" : "diff", " ", $n[0] === $n[0] ? "same" : "diff", "\n";
$b = new Box(5);
$b->v = $b->v + 1;
echo $b->v, "\n";
$b->v = "str";
echo $b->v, "\n";
$b->v = [1, 2, 3];
echo is_array($b->v) ? "arr" : "no", "\n";
$b->v = PHP_INT_MAX;
echo $b->v, "\n";
$t = 0;
foreach ([1, 2.5, "3", true, null] as $x) { $t = $t + $x; }
echo $t, "\n";
$z = id(5);
echo $z, "\n";
$z = null;
echo $z === null ? "null" : "set", "\n";
