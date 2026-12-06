<?php
// sprintf %g / %G drops php's ".0" when the mantissa of the exponent form is integral (1e20 -> "1E+20", php "1.0E+20")
// issue: #748
echo sprintf("%G|%g|%G|%e", 1e20, 1e20, 1.5e20, 1e20), "\n";
$f = "%g";
echo sprintf($f, 1e-10), "\n";
