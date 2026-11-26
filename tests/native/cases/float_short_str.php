<?php
// float to string: the short-decimal path (FloatRuntime::SHORT_P / SHORT_J) against php at its edges (precision 14, exponent bounds)
$fixed = [0.1, 0.5, -1.5, 2000.5, 1e14, 99999999999999.0, 99999999999999.5, 12345678901234.0, 1234567890123.4, 123456789012.345, 0.0001, 0.00001, 1e-4, 9.99e-5, -0.0, 0.0, 1.0, 100.0, 1e13, 3.0e13 + 0.25, 0.1 + 0.2, 1/3, 2.5e-4, 7.0E-10, 1.5e300];
foreach ($fixed as $f) { echo $f, ' ', (string)$f, ' ', "x$f", ' ', var_export($f, true), ' ', json_encode($f), "\n"; }
