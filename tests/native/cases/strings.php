<?php
function greet(string $who, int $n): string { return "hi " . $who . "#" . $n; }
function pass(string $s): string { return $s; }
function twice(string $s): string { $t = $s . $s; return $t; }
$s = "";
for ($i = 0; $i < 20; $i++) { $s = $s . $i . ","; }
echo $s, "\n", strlen($s), "\n";
echo greet("bob", 7), "\n";
$a = "x";
$b = $a;
$a = $a . "y";
echo $a, $b, "\n";
$c = pass($a);
$a = "z";
echo $c, $a, twice("ab"), "\n";
echo strtoupper("Hello, World!"), " ", str_repeat("=-", 5), " ", strlen(str_repeat("ab", 1000)), "\n";
$f = 2.5;
echo "f=" . $f . " i=" . -42 . " b=" . true . "|" . false . "|", "\n";
echo (string)PHP_INT_MAX, " ", (string)PHP_INT_MIN, " ", (string)0, "\n";
$u = "a";
$u = $u . $u;
$u = $u . $u;
echo $u, " ", strlen($u), "\n";
greet("discard", 1);
