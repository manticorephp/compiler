<?php
// A switch over a computed float / int / bool subject with loosely compared arms (Carbon CarbonInterval::fromString `switch (round($fraction, 6))`).
function f(string $value): string {
    $intValue = (int) $value;
    $fraction = (float) $value - $intValue;
    switch (round($fraction, 6)) {
        case 1: $fraction = 0; $intValue++; break;
        case 0: $fraction = 0; break;
        case '0.5': return "half $intValue";
    }
    switch ($intValue > 2) { case 'x': return "big $intValue $fraction"; }
    switch ((int)$value * 2) { case 2.0: return 'two'; case '4': return 'four'; }
    return "$intValue $fraction";
}
foreach (['1', '2.9999999', '0.5', '3.25', '0', '1.0', '2'] as $v) { echo f($v), "\n"; }
