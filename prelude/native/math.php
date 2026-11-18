<?php

// Native-backend runtime in PHP (docs/design/native/stdlib.md): bodies for LLVM codegen builtins that
// have no stdlib twin. Read only by a native compile (Compile\Native\StdlibSource), demand-pruned like the
// stdlib; the LLVM path never reads this directory.

/**
 * php's round() (PHP_ROUND_HALF_UP), reconstructed against php 8.5 (0 differences on two random sets, 1.9M values and
 * precisions): take the integral part at the scale; when the next integral divided back is the same double as
 * the value, the value IS that next step (php's guard against the floor landing one short); then step away from
 * zero when the value reaches the midpoint computed back in the value's own scale (so 1.955 * 100 =
 * 195.49999999999997 still rounds up). A scaled value of 1e16 or more has no decimal left and comes back as is.
 * ponytail: the other rounding modes throw (only HALF_UP).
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
    if ($places === 0 && floor($value) == $value) {
        // an integral value at precision 0 is its own answer (every double past 2^52 is one; the midpoint
        // test below would see (t + 0.5) round to t there and step it)
        return $value;
    }
    $exp = __nat_pow10($places < 0 ? -$places : $places);
    $scaled = $places > 0 ? $value * $exp : $value / $exp;
    if (!(($scaled < 0.0 ? -$scaled : $scaled) < 1e16)) {
        return $value;
    }
    $neg = $value < 0.0;
    $tmp = $neg ? ceil($scaled) : floor($scaled);
    $next = $neg ? $tmp - 1.0 : $tmp + 1.0;
    if (($places > 0 ? $next / $exp : $next * $exp) == $value) {
        $tmp = $next;
    }
    $abs = $neg ? -$tmp : $tmp;
    $edge = $places > 0 ? ($abs + 0.5) / $exp : ($abs + 0.5) * $exp;
    if (($neg ? -$value : $value) >= $edge) {
        $tmp = $neg ? $tmp - 1.0 : $tmp + 1.0;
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
