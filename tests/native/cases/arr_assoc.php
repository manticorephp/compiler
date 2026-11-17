<?php
// String- and int-keyed hashed arrays: literal, read, write, isset, ??, unset, count, insertion order, cell keys.
/** @param array<string, int> $m */
function total(array $m): int { $t = 0; foreach ($m as $v) { $t += $v; } return $t; }
/** @param array<string, int> $m */
function show(array $m): string { $s = ""; foreach ($m as $k => $v) { $s = $s . $k . "=" . $v . " "; } return $s; }
/** @return array<string, int> */
function counts(array $words): array {
    /** @var array<string, int> $c */
    $c = [];
    foreach ($words as $w) { if (isset($c[$w])) { $c[$w] = $c[$w] + 1; } else { $c[$w] = 1; } }
    return $c;
}

$ages = ["bob" => 31, "alice" => 27, "carol" => 45];
$ages["dave"] = 19;
$ages["alice"] = 28;
echo $ages["alice"], " ", $ages["dave"], " ", count($ages), " ", total($ages), "\n";
echo show($ages), "\n";
echo isset($ages["bob"]) ? "y" : "n", isset($ages["zed"]) ? "y" : "n", "\n";
echo ($ages["zed"] ?? -1), " ", ($ages["bob"] ?? -1), "\n";
unset($ages["bob"]);
echo count($ages), " ", show($ages), "\n";
$ages["bob"] = 50;
echo show($ages), "\n";
$copy = $ages;
$copy["carol"] = 1;
unset($copy["dave"]);
echo show($ages), "| ", show($copy), "\n";
$c = counts(["a", "b", "a", "c", "b", "a", "d"]);
echo show($c), count($c), "\n";
$n = ["10" => 1, "x" => 2, "007" => 3, "-5" => 4];
foreach ($n as $k => $v) { echo $k, "/", $v, " "; }
echo "\n";
echo $n[10], " ", $n["007"], " ", $n[-5], " ", isset($n["10"]) ? "y" : "n", "\n";
$sparse = [5 => "five", 1 => "one"];
$sparse[3] = "three";
$sparse[] = "next";
foreach ($sparse as $sk => $sv) { echo $sk, ":", $sv, " "; }
echo "\n";
$labels = ["k1" => "v1", "k2" => "v2"];
$key = "k" . 3;
$labels[$key] = "v" . 3;
$labels["k1"] = "w1";
foreach ($labels as $lk => $lv) { echo $lk, "->", $lv, " "; }
echo array_key_exists("k2", $labels) ? "Y" : "N", array_key_exists("k9", $labels) ? "Y" : "N", "\n";
$cnt = ["x" => 0];
foreach (["p", "q", "p", "x"] as $w) { $cnt[$w] = ($cnt[$w] ?? 0) + 1; }
echo show($cnt), "\n";
$ids = [];
for ($i = 0; $i < 20; $i++) { $ids[$i * 7] = $i; }
unset($ids[14]);
unset($ids[70]);
$ids[14] = 100;
$sum = 0;
foreach ($ids as $ik => $iv) { $sum += $ik * $iv; }
echo count($ids), " ", $sum, " ", $ids[14], " ", isset($ids[70]) ? "y" : "n", "\n";
