<?php
// `[...$xs]` keeps a shared reference element (an rc-1 one unwraps); a spread into a by-ref pack binds references.
$a = 1;
$r = [&$a, 2, "k" => &$a];
$c = [0, ...$r];
$c[1] = 5;
$c["k"] = 6;
$c[2] = 7;
var_dump($a, $r[1], count($c));
$x = [10];
$y = &$x[0];
unset($y);
$z = [...$x];
$z[0] = 11;
var_dump($x[0]);
function put(&...$p) { foreach ($p as $i => &$v) { $v = "p$i"; } }
$b = 1; $rest = [2, 3];
put($b, ...$rest);
echo json_encode([$b, $rest]), "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $q = $i;
    $l = [&$q, "s" . $i, "t" => &$q];
    $n = [...$l, ...[$i]];
    $n[0] = $i + 1;
    $u = [1, 2];
    put($q, ...$u);
}
echo $q, " ", $n[0], " ", $u[1], "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
