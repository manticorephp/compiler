<?php
// 200k iterations of the stdlib string / array / format functions compiled from their PHP bodies: flat memory
$m0 = memory_get_peak_usage();
$acc = 0;
for ($i = 0; $i < 200000; $i++) {
    $s = "item" . $i;
    $p = str_pad($s, 12, "*", STR_PAD_BOTH);
    $t = trim("  " . $s . "  ");
    $u = ucfirst(strtolower($s));
    $r = str_replace("item", "it", $s);
    $f = sprintf("%05d|%s|%.2f", $i, $s, $i / 7);
    $n = number_format($i * 1.5, 1);
    $q = substr($p, 2, 5) . $p[0];
    $e = explode("|", $f);
    $j = implode("-", [$i, $s, 2.5]);
    $k = array_keys(["a" => $i, "b" => $s]);
    $v = print_r([$i, $s], true);
    $x = var_export($i % 3 === 0 ? $s : $i, true);
    $acc = $acc + strlen($p) + strlen($t) + strlen($u) + strlen($r) + strlen($f) + strlen($n) + strlen($q)
        + count($e) + strlen($j) + count($k) + strlen($v) + strlen($x) + (int)round($i / 3);
}
echo $acc, "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
