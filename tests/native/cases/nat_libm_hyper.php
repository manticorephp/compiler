<?php
// log1p / expm1 / asinh / acosh / atanh are libm's: their poles are INF, not a division by zero.
var_dump(atanh(1.0), atanh(-1.0), log1p(-1.0), expm1(-INF), is_nan(acosh(0.5)), is_nan(atanh(2.0)));
printf("%.12e %.12e %.12e\n", log1p(1e-10), expm1(1e-10), asinh(-3.0));
