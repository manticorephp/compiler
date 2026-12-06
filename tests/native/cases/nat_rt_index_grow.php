<?php
// bucket index doubles in place past 0.7 load: insert through several doublings with lookups interleaved
$a = [];
for ($i = 0; $i < 5000; $i++) {
    $k = "key" . $i;
    if (isset($a[$k])) { echo "dup $i\n"; }
    $a[$k] = $i;
    if ($i % 997 === 0) { echo $k, "=", $a[$k], " n=", count($a), "\n"; }
}
$ok = true;
for ($i = 0; $i < 5000; $i++) { if ($a["key$i"] !== $i) { $ok = false; } }
var_dump($ok);
for ($i = 0; $i < 5000; $i += 3) { unset($a["key$i"]); }
var_dump(count($a), isset($a["key3"]), isset($a["key4"]), $a["key4999"]);
$b = $a;
$b["new"] = 1;
for ($i = 5000; $i < 9000; $i++) { $b["key$i"] = $i; if (!isset($b["key$i"])) { echo "lost $i\n"; } }
var_dump(count($a), count($b), $a["key4"], $b["key8999"], isset($a["new"]));
$first = array_key_first($b); $last = array_key_last($b);
echo $first, " ", $last, "\n";
$n = 0; $sum = 0;
foreach ($b as $k => $v) { if ($n++ < 3) { echo $k, " "; } $sum += $v; }
echo "\n", $sum, "\n";
$m = [];
for ($i = 0; $i < 3000; $i++) { $m[$i * 7919] = $i; if ($m[$i * 7919] !== $i) { echo "int lost\n"; } }
$m["s"] = 1;
var_dump(count($m), $m[7919 * 2999], $m["s"]);
