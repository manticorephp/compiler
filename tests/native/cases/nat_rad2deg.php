<?php
// rad2deg / deg2rad as php computes them.
function r(float $x): float { return $x; }
var_dump(rad2deg(r(M_PI)), deg2rad(r(180.0)), rad2deg(r(1.0)), deg2rad(r(57.29577951308232)));
