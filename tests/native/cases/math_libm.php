<?php
// php's math functions over libm (native builtins): fmod, trig, hyperbolic, exp, log
foreach ([[10, 3], [-10, 3], [5.5, 1.5], [1e20, 7], [0.0, 1], [1, 0], [-0.0, 2], [INF, 2], [7, INF]] as [$x, $y]) {
    var_dump(fmod($x, $y));
}
$m = '3.5';
var_dump(fmod((float)$m, 2), fmod(PHP_INT_MAX, 10));
foreach ([0.5, 1, -2.25, 0] as $x) {
    echo sin($x), ' ', cos($x), ' ', tan($x), ' ', atan($x), ' ', sinh($x), ' ', cosh($x), ' ', tanh($x), ' ', exp($x), "\n";
}
echo asin(0.5), ' ', acos(0.5), ' ', atan2(1, 2), ' ', hypot(3, 4), ' ', log10(1000), ' ', log(M_E), ' ', log(8, 2), ' ', log(0), "\n";
