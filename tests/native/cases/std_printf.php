<?php
printf("%d items, %s, %.2f%%\n", 42, "abc", 99.5);
echo sprintf("[%5d|%-5d|%05d|%x|%X|%o|%b|%c]", 42, 42, 42, 255, 255, 8, 5, 65), "\n";
echo sprintf("[%10s|%-10s|%'*10s|%.2s]", "right", "left", "star", "trunc"), "\n";
echo sprintf("%.3e %E %g %G", 12345.678, 0.00012, 0.0001, 1.5e20), "\n";
echo sprintf("%2\$s %1\$s %2\$s", "a", "b"), "\n";
echo sprintf("%+d %+d %u", 5, -5, 3), "\n";
echo sprintf("%f %.0f %.10f", 1.5, 2.5, 1/3), "\n";
echo sprintf("no args"), "|", sprintf("%s", true), "|", sprintf("%d", "12abc"), "\n";
$n = printf("%s=%d\n", "x", 7);
echo $n, "\n";
echo round(2.5), " ", round(-2.5), " ", round(1.955, 2), " ", round(1234.5678, -2), " ", round(5.045, 2), " ", round(5.055, 2), "\n";
var_dump(round(3.14159, 3), round(7), floor(2.7), ceil(2.1), abs(-3), abs(-2.5));
echo max(1, 5, 3), " ", min(4, 2, 8), " ", max(3.5, 9.25, 1.0), " ", min(1.5, 0.5), "\n";
