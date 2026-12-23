<?php
// A by-ref foreach that never runs (empty array, branch not taken) leaves $v a plain local: reads and writes after it work.
function g(array $r, bool $b) { if ($b) { foreach ($r as &$v) { $v *= 2; } } else { foreach ($r as &$v) { $v *= 3; } $v = 7; } return $r; }
function h(array $r, bool $b) { if ($b) { foreach ($r as &$v) { $v *= 2; } } $v = 9; var_dump($v); return $r; }
function u(array $r) { foreach ($r as &$v) { $v *= 2; } unset($v); foreach ($r as &$v) { $v += 1; } $v = 50; return $r; }
function p(array $r, $v) { echo $v, "\n"; foreach ($r as &$v) { $v *= 2; } echo $v, "\n"; return $r; }
function s(array $r) { $v = "old"; foreach ($r as &$v) { $v .= "!"; } echo $v, "\n"; return $r; }
function k(array $r) { $v = "old"; foreach ($r as &$v) { $v *= 2; } echo $v, "\n"; return $r; }
function gen(array $r, bool $b) { if ($b) { foreach ($r as &$v) { $v *= 2; yield $v; } } $v = 9; yield json_encode($r) . $v; }
foreach ([[], [1, 2]] as $a) { foreach ([false, true] as $b) {
  echo json_encode(g($a, $b)), json_encode(h($a, $b)), "\n"; foreach (gen($a, $b) as $x) echo $x, ";"; echo "\n"; }
  echo json_encode(u($a)), json_encode(p($a, 4)), "\n"; echo json_encode(k($a)), "\n"; }
echo json_encode(s([])), json_encode(s(["a"])), "\n";
function cond(array $r, bool $b) { if ($b) { foreach ($r as $k => &$v) { $v *= 2; } $v = "z"; } var_dump(isset($k)); echo $k ?? "-", "\n"; return $r; }
function br(array $r, bool $b) { if ($b) { foreach ($r as &$v) { $v *= 2; } } $v = 9; return $r; }
function sib(array $r, bool $b) { if ($b) { foreach ($r as &$v) { $v *= 2; } } else { foreach ($r as &$v) { $v *= 3; } $v = 7; } return $r; }
function us(array $r) { foreach ($r as &$v) { $v *= 2; } unset($v); var_dump(isset($v)); foreach ($r as &$v) { $v += 1; } unset($v); $v = 50; return $r; }
function flat() { $v = str_repeat("a", 10000); $e = []; foreach ($e as &$v) {} $v = str_repeat("b", 10000); return strlen($v); }
function flatn(array $r) { foreach ($r as &$v) { $v .= "!"; } $v = str_repeat("c", 10000); return strlen($v); }
foreach ([false, true] as $b) { echo json_encode(cond([1, 2], $b)), json_encode(br([], $b)), json_encode(br([1], $b)), json_encode(sib([], $b)), json_encode(sib([1], $b)), "\n"; }
echo json_encode(us([1, 2])), json_encode(us([])), "\n";
flat(); flatn([]);
$m = memory_get_peak_usage();
for ($i = 0; $i < 20000; $i++) { flat(); flatn([]); flatn(["x"]); }
echo memory_get_peak_usage() - $m < 20000000 ? "flat" : "grew " . (memory_get_peak_usage() - $m), "\n";
function gp(array $r, $v) { yield $v; foreach ($r as &$v) { $v *= 2; yield $v; } yield $v; }
function gs(array $r, bool $b) { if ($b) { foreach ($r as &$v) { $v .= "!"; } } else { foreach ($r as &$v) {} $v = "s"; } yield $v; yield json_encode($r); }
foreach ([[], [1, 2]] as $a) {
    foreach (gp($a, 4) as $x) { echo $x, ";"; }
    foreach (gs($a, false) as $x) { echo $x, ";"; }
    echo "\n";
}
$none = [];
foreach ($none as &$top) {}
$top = 3;
echo $top, "\n";
$some = [1, 2];
foreach ($some as &$last) { $last *= 5; }
$last = 8;
echo json_encode($some), "\n";
function un(array $r) { foreach ($r as &$v) {} var_dump($v, $v === null); }
function gst(array $r) { static $v = 1; yield $v; foreach ($r as &$v) { $v *= 2; yield $v; } $v = 7; yield $v; }
function ggl(array $r) { global $gv; yield $gv; foreach ($r as &$gv) { $gv *= 2; yield $gv; } $gv = 7; yield $gv; }
un([]);
$z = []; foreach ($z as &$top) {} var_dump($top);
foreach ([[], [1], []] as $a) { foreach (gst($a) as $x) { echo $x, ","; } echo "\n"; }
$gv = 1;
foreach ([[], [1], []] as $a) { foreach (ggl($a) as $x) { echo $x, ","; } echo $gv, "\n"; }
