<?php
// Many keys: the bucket index (lazy build, incremental adds, load-factor rebuilds, backshift deletes) and order.
/** @return array<string, int> */
function build(int $n): array {
    /** @var array<string, int> $m */
    $m = [];
    for ($i = 0; $i < $n; $i++) { $m["key" . $i] = $i; }
    return $m;
}
$m = build(20000);
$hit = 0;
for ($i = 0; $i < 20000; $i += 3) { $hit += $m["key" . $i]; }
echo count($m), " ", $hit, " ", isset($m["key19999"]) ? "y" : "n", isset($m["key20000"]) ? "y" : "n", "\n";
for ($i = 0; $i < 20000; $i += 2) { unset($m["key" . $i]); }
echo count($m), " ", isset($m["key4"]) ? "y" : "n", isset($m["key5"]) ? "y" : "n", " ", $m["key19999"], "\n";
for ($i = 0; $i < 100; $i++) { $m["key" . ($i * 2)] = -$i; }
$first = "";
$n = 0;
$acc = 0;
foreach ($m as $k => $v) {
    if ($n < 3) { $first = $first . $k . "=" . $v . " "; }
    $n++;
    $acc = ($acc * 31 + $v) % 1000000007;
}
echo $first, $n, " ", $acc, "\n";
$ints = [];
for ($i = 0; $i < 5000; $i++) { $ints[$i * 4096] = $i; }
for ($i = 0; $i < 5000; $i += 5) { unset($ints[$i * 4096]); }
$s = 0;
for ($i = 0; $i < 5000; $i++) { $s += $ints[$i * 4096] ?? 0; }
echo count($ints), " ", $s, "\n";
$neg = [];
for ($i = -50; $i < 50; $i++) { $neg[$i * 3] = $i; }
echo count($neg), " ", $neg[-150], " ", $neg[147], " ", isset($neg[1]) ? "y" : "n", "\n";
$churn = ["hot" => 0];
for ($i = 0; $i < 100000; $i++) { $churn["hot"] = $i; unset($churn["hot"]); $churn["k" . ($i % 7)] = $i; }
echo count($churn), "\n";
