<?php
// get_defined_vars() lowers to a stdlib helper the source never names: its demand is static (one front-end round)
function scope(int $a, string $b): array
{
    $c = $a * 2;
    if ($a > 5) {
        $d = 'late';
    }
    return get_defined_vars();
}
var_dump(scope(1, 'x'));
var_dump(array_keys(scope(9, 'y')));
