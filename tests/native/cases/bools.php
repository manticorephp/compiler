<?php
function ispos(int $x): bool { return $x > 0; }
function both(int $a, int $b): bool { return $a > 0 && $b > 0; }
function either(int $a, int $b): bool { return $a > 0 || $b > 0; }
echo true, "|", false, "|", ispos(3), "|", ispos(-3), "|", !ispos(-3), "\n";
echo both(1, 1), "|", both(1, -1), "|", either(-1, 1), "|", either(-1, -1), "\n";
$t = ispos(5);
$f = ispos(-5);
echo $t == true, "|", $t === $f, "|", $t != $f, "|", (int)$t + (int)$t, "\n";
$z = 0;
$n = $z ?: 42;
$m = 7 ?: 42;
echo $n, " ", $m, " ", (ispos(1) ? 10 : 20), " ", (both(0, 1) ? 10 : 20), "\n";
if (!$f && ($t || $f)) { echo "ok\n"; }
