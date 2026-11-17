<?php
// Inlined by-ref callees: the copy-in / copy-out frame slots become registers (SlotPromote).
function swap(int &$x, int &$y): void { $t = $x; $x = $y; $y = $t; }
function acc(int &$s, int $i): void { $s += $i; }
function facc(float &$f, float $d): void { $f += $d; }
function both(int &$a, int &$b): void { $a++; $b += 2; }
function sapp(string &$s, int $i): void { $s .= $i % 10; }
function push(array &$a, int $v): void { $a[] = $v; }
$a = 1; $b = 2; $s = 0; $f = 0.0; $str = ''; $arr = [];
for ($i = 0; $i < 300000; $i++) {
    swap($a, $b); $s += $a; acc($s, $i); facc($f, 0.25);
    if ($i < 40) { sapp($str, $i); push($arr, $i * 3); }
}
$q = 5; both($q, $q);
echo $a, " ", $b, " ", $s, " ", $f, " ", $str, " ", count($arr), " ", $arr[39], " ", $q, "\n";
