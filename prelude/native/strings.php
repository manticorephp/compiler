<?php

// Native-backend runtime in PHP: string builtins without a stdlib twin (see math.php).

/** `implode` over any element type (the native builtin covers string elements inline). */
function __nat_implode(string $separator, mixed $array): string
{
    $out = '';
    $first = true;
    foreach ($array as $v) {
        if (!$first) {
            $out .= $separator;
        }
        $first = false;
        $out .= (string)$v;
    }
    return $out;
}
