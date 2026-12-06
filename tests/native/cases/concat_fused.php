<?php
function mix(string $s, int $i, float $f, bool $b): string { return $s . "|" . $i . "|" . $f . "|" . $b . "|" . !$b . "|" . $s; }
function inner(float $x): string { return strtoupper("e" . $x . "x") . $x; }
function six(float $a): string { return $a . "," . ($a * 2) . "," . ($a * 3) . "," . ($a * 4) . "," . ($a * 5) . "," . ($a * 6); }
function interp(string $name, int $n, float $r): string { return "name={$name} n={$n} r={$r} end"; }
echo mix("ab", 0, 0.5, true), "\n";
echo mix("", -7, -2.25, false), "\n";
echo mix("x", PHP_INT_MAX, 1e100, true), "\n";
echo mix("y", PHP_INT_MIN, -1.0E-10, false), "\n";
echo "a" . 1.5 . inner(2.5) . 3.5 . "z", "\n";
echo six(0.1), "\n";
echo interp("bob", 42, 3.75), "\n";
echo interp("", 0, 0.0), "\n";
$s = "";
for ($i = 0; $i < 12; $i++) { $s .= $i . ":" . ($i * 0.25) . ";"; }
echo $s, " ", strlen($s), "\n";
$t = "k";
$t .= $t;
$t .= $t . "!";
$t = $t . $t . "?";
echo $t, " ", strlen($t), "\n";
$u = "seed";
$v = $u;
$u .= "-" . 10 . "-" . 2.5;
echo $u, " ", $v, "\n";
$w = "";
for ($i = 0; $i < 40; $i++) { $w .= "0123456789"; }
$w .= "end" . strlen($w);
echo strlen($w), " ", substr_count_check($w), "\n";
function substr_count_check(string $s): string { return strlen($s) > 400 ? "ok" : "bad"; }
$big = "";
for ($i = 0; $i < 3000; $i++) { $big .= $i . ","; }
echo strlen($big), " ", md5_len($big), "\n";
function md5_len(string $s): int { $n = 0; for ($i = 0; $i < strlen($s); $i++) { $n += 1; } return $n; }
$z = 5;
echo "v=" . $z . "," . ($z + 1) . "," . -$z . "," . ($z * 1.5) . "\n";
echo "[" . 1 . 2 . 3 . "]" . 4.0 . 5 . 6.5, "\n";
