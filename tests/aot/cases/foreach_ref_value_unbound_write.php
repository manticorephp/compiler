<?php
// A by-ref foreach over an empty array leaves $v a plain local: reads and writes after it work.
function c(array $r) { foreach ($r as &$v) { $v *= 2; } $v = 9; return $r; }
function k(array $r) { $v = 5; foreach ($r as &$v) { $v *= 2; } echo $v, "\n"; return $r; }
function s(array $r) { $v = "old"; foreach ($r as &$v) { $v .= "!"; } echo $v, "\n"; $v .= "?"; return $r; }
function m(array $r) { foreach ($r as &$v) { $v = [$v]; } $v = 1; $c = $r; return $c; }
function o(array $r) { for ($i = 0; $i < 3; $i++) { foreach ($r as &$v) { $v += 1; } $v = 100 + $i; } return $r; }
function g(array $r) { foreach ($r as &$v) { $v *= 2; yield $v; } $v = 9; yield json_encode($r); }
function sw(array $r) { switch (1) { case 1: foreach ($r as &$v) { $v *= 2; } $v = 9; } return $r; }
foreach ([[], [1, 2]] as $a) {
    echo json_encode(c($a)), json_encode(k($a)), "\n";
    echo json_encode(m($a)), json_encode(o($a)), json_encode(sw($a)), "\n";
    foreach (g($a) as $x) { echo $x, ";"; } echo "\n";
}
echo json_encode(s([])), json_encode(s(["a"])), "\n";
