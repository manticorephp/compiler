<?php
function &counter(): int { static $c = 0; return $c; }
function &name(): string { static $s = "n"; return $s; }
$g = 1;
function &gref(): int { global $g; return $g; }
function &fresh(int $v): int { $x = $v * 2; return $x; }
$r = &counter(); $r += 10; echo counter(), "\n";
$r = 3; echo counter(), "\n";
$s = &name(); $s .= "ame"; echo name(), "\n";
$h = &gref(); $h = 42; echo $g, "\n";
$f = &fresh(4); $f++; echo $f, " ", fresh(1), "\n";
echo counter() + 1, "\n";
function alias(int &$p): void { $q = &$p; $q = $q * 3; }
$a = 2; alias($a); echo $a, "\n";
function galias(): void { global $g; $t = &$g; $t++; }
galias(); echo $g, "\n";
function rebind(int &$p, int &$o): int { $q = &$p; $q = 1; $q = &$o; $q = 2; return $p * 10 + $o; }
$x = 0; $y = 0; echo rebind($x, $y), " ", $x, $y, "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) { $s = &name(); $s = "v" . $i; $f = &fresh($i); }
echo name(), "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
