<?php
// %g and %G keep .0 on integral mantissas in exponent form, before padding.
echo sprintf("%G|%g|%G|%e", 1e20, 1e20, 1.5e20, 1e20), "\n";
$f = "%g";
echo sprintf($f, 1e-10), "\n";
echo sprintf("[%+010g][%-10G][%.0e][%s]", -1e20, 1e-8, 1e20, "1e+20"), "\n";
