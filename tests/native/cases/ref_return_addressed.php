<?php
// Returning a cell local that lives in a box (handed by reference to a dynamic call) hands the caller its own count.
function mk(): \Closure { return static function ($v, &$objects) { $objects[] = $v; }; }
function run(\Closure $h, int $i): array {
    $objects = [1, 'a', [2]];
    $h('x' . $i, $objects);
    return $objects;
}
echo json_encode(run(mk(), 0)), "\n";
$m0 = memory_get_peak_usage();
$f = mk();
for ($i = 0; $i < 200000; $i++) {
    $r = run($f, $i);
}
echo json_encode($r), "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
