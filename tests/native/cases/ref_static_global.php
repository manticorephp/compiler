<?php
function cnt(): int { static $n = 0; $n++; return $n; }
$g = 5;
function bump(): void { global $g; $g = $g + 1; }
function acc(int $v): array { static $all = []; $all[] = $v; return $all; }
function inc(int &$x): void { $x++; }
function viaRef(): void { global $g; inc($g); }
function label(string $p): string { static $s = "<"; $s .= $p; return $s; }
function fl(): float { static $f = 0.5; $f *= 2.0; return $f; }
$gs = "a";
function app(): void { global $gs; $gs .= "b"; }
cnt(); cnt(); echo cnt(), "\n";
bump(); echo $g, "\n";
acc(1); acc(2); echo count(acc(3)), "\n";
viaRef(); viaRef(); echo $g, "\n";
label("x"); echo label("y"), "\n";
fl(); echo fl(), "\n";
app(); app(); echo $gs, "\n";
$g = 100; bump(); echo $g, "\n";
inc($g); echo $g, "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) { $gs = "s" . $i; app(); }
echo $gs, "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
