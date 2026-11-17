<?php
function ap(string &$s): void { $s .= "x"; }
function set(string &$s, string $v): void { $s = $v; }
function wrap(string &$s): void { $s = "[" . $s . "]"; }
function twice(string &$s): void { ap($s); ap($s); }
$s = "";
for ($i = 0; $i < 100000; $i++) { ap($s); }
echo strlen($s), "\n";
$t = "abc"; set($t, "de" . "f"); echo $t, "\n";
$u = "q"; wrap($u); wrap($u); echo $u, "\n";
$w = "w"; twice($w); echo $w, "\n";
$k = "keep"; $copy = $k; ap($k); echo $copy, " ", $k, "\n";
function self_(string &$s): void { $s = $s . $s; }
$z = "ab"; self_($z); echo $z, "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) { $v = "v" . $i; set($v, "n" . $i); wrap($v); }
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
