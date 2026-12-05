<?php
// a literal sprintf format is parsed at compile time: per-conversion helpers, the runtime engine for the rest
$i = 42; $n = -7; $f = 3.14159; $z = -0.0; $s = "abc"; $big = PHP_INT_MAX;
echo sprintf("%05d-%.2f-%s", $i, $i * 1.5, "row"), "\n";
echo sprintf("[%d] [%5d] [%-5d] [%+d] [%+05d] [%05d]", $n, $n, $n, $i, $i, $n), "\n";
echo sprintf("[%f] [%.0f] [%10.3f] [%-10.1f] [%+.2f] [%F]", $f, $f, $f, $f, $f, $f), "\n";
echo sprintf("[%.2f] [%.1f] [%f]", $z, INF, NAN), "\n";
echo sprintf("[%s] [%5s] [%-5s] [%'*8s] [%.2s]", $s, $s, $s, $s, $s), "\n";
echo sprintf("%x %X %o %b %c %e %u %%", 255, 255, 8, 5, 65, 12345.678, 3), "\n";
echo sprintf("%d%%", $i), sprintf("%d", $big), sprintf(" %s|%s", $i, $f), "\n";
echo sprintf("%2\$s %1\$s", "a", "b"), "\n";
$k = printf("%03d:%s\n", 7, "x");
echo $k, "\n";
for ($r = 0; $r < 3; $r++) { echo sprintf("row %d of %d: %.1f%%\n", $r, 3, $r * 33.3); }
