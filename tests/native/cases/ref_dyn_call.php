<?php
// A dynamic call binds a variable argument by reference when its run-time target takes that parameter by reference
// (php's ZEND_SEND_VAR_EX): locals, elements, properties; a by-value target gets the value.
function inc(&$v) { $v++; }
function show($v) { echo "show ", $v, "\n"; }
class Box { public $v = 1; public int $n = 5; public array $a = [1, 2]; }
function run(string $f): void {
    $x = 1;
    $f($x);
    echo $f, " ", $x, "\n";
    $arr = [10, 20];
    $f($arr[1]);
    echo json_encode($arr), "\n";
    $b = new Box();
    $f($b->v);
    $f($b->n);
    $f($b->a[0]);
    echo $b->v, " ", $b->n, " ", json_encode($b->a), "\n";
}
run('inc');
run('show');
$c = function (&$z) { $z .= "+"; };
$s = "s";
$c2 = $argc > 5 ? 'show' : $c;
$c2($s);
echo $s, "\n";
$m0 = memory_get_peak_usage();
$f = $argc > 5 ? 'show' : 'inc';
for ($i = 0; $i < 200000; $i++) {
    $k = $i;
    $l = [$k];
    $f($l[0]);
    $o = new Box();
    $f($o->v);
}
echo $l[0], " ", $o->v, "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
