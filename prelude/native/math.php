<?php

// Native-backend runtime in PHP (docs/design/native/stdlib.md): bodies for LLVM codegen builtins that
// have no stdlib twin. Read only by a native compile (Compile\Native\StdlibSource), demand-pruned like the
// stdlib; the LLVM path never reads this directory.

/**
 * php's round() (PHP_ROUND_HALF_UP): split off the integral part at the scale and step away from zero
 * when the value reaches the decimal midpoint — the midpoint computed back in the value's own scale, so
 * a binary near-miss (1.955 * 100 = 195.49999999999997) still rounds up. A scaled value past 2^53 has no
 * fraction left and comes back unchanged. Verified against php 8.5 on 300k random cases: equal except
 * 51, all with |value * 10^places| in [7e15, 2^53), where php's answer is 2 ulps off this one.
 * ponytail: the other rounding modes are refused (only HALF_UP).
 */
function round(int|float $num, int $precision = 0, int $mode = PHP_ROUND_HALF_UP): float
{
    if ($mode !== PHP_ROUND_HALF_UP) {
        throw new \ValueError('round(): only PHP_ROUND_HALF_UP is supported by the native backend');
    }
    $value = (float)$num;
    if ($value == 0.0 || $value !== $value || $value - $value !== 0.0) {
        return $value;
    }
    $places = $precision;
    $exp = __nat_pow10($places < 0 ? -$places : $places);
    $scaled = $places > 0 ? $value * $exp : $value / $exp;
    if (!(($scaled < 0.0 ? -$scaled : $scaled) < 9007199254740992.0)) {
        return $value;
    }
    $tmp = $value >= 0.0 ? floor($scaled) : ceil($scaled);
    $abs = $value < 0.0 ? -$tmp : $tmp;
    $edge = $places > 0 ? ($abs + 0.5) / $exp : ($abs + 0.5) * $exp;
    if (($value < 0.0 ? -$value : $value) >= $edge) {
        $tmp = $value < 0.0 ? $tmp - 1.0 : $tmp + 1.0;
    }
    return $places > 0 ? $tmp / $exp : $tmp * $exp;
}

/** 10^p as php_intpow10 (exact up to 22). */
function __nat_pow10(int $p): float
{
    $r = 1.0;
    for ($i = 0; $i < $p; $i++) {
        $r = $r * 10.0;
    }
    return $r;
}
