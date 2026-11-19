<?php
// Element writes through a cell element (`$q["a"][] = 3` with `$q` / `$q["a"]` cells): every level separated, written back.
function mk(): mixed { return ["a" => [1], "b" => "x"]; }
$q = mk();
$q["a"][] = 3;
$q["c"]["d"] = 4;
$q["c"]["e"][] = 5;
$w = $q;
$w["a"][0] = 9;
var_dump($q["a"], $q["c"], $w["a"]);
$r = &$q["a"];
$q["a"][] = 7;
echo count($r), "\n";
function f(mixed $p): mixed { $p["x"]["y"] = 1; return $p; }
echo json_encode([f(null), f(["x" => ["z" => 2]])]), "\n";
function g(string $n): void {
    $b = [];
    $b["y" . $n][] = $b[$n] = 5;
    echo json_encode($b), "\n";
}
g("a");
class H { public $p = []; }
$h = new H();
$h->p["k"][] = "v";
$h->p["k"][] = "w";
echo json_encode($h->p), "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $t = mk();
    $t["a"][] = "s" . $i;
    $t["n"]["m"][] = $i;
    $u = $t;
    $u["n"]["m"][0] = "x" . $i;
}
echo count($t["a"]), " ", $u["n"]["m"][0], " ", $t["n"]["m"][0], "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
