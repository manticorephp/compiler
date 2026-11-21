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

/** `int ** int` where the front end typed the result int (`**` in a native program, Routes::IPOW): a non-negative exponent. */
function __nat_ipow(int $base, int $exp): int
{
    $r = 1;
    while ($exp > 0) {
        if (($exp & 1) === 1) {
            $r = $r * $base;
        }
        $exp = $exp >> 1;
        if ($exp > 0) {
            $base = $base * $base;
        }
    }
    return $r;
}

/** `**` over numbers or numeric cells (Routes::POW): int ** non-negative int stays exact while it fits, else a float. */
function __nat_pow(mixed $base, mixed $exp): int|float
{
    $b = $base + 0;
    $e = $exp + 0;
    $f = __nat_fpow((float)$b, (float)$e);
    if (is_int($b) && is_int($e) && $e >= 0 && $f > -9.2e18 && $f < 9.2e18) {
        return __nat_ipow($b, $e);
    }
    return $f;
}

#[\Ffi\Library('m'), \Ffi\Symbol('pow'), \Ffi\CType('double')]
function __nat_fpow(#[\Ffi\CType('double')] float $b, #[\Ffi\CType('double')] float $e): float {}

/**
 * `intval($value, $base)`, base ≠ 10 (Routes::INTVAL_BASE): a non-string by (int); a string as php reads it — leading
 * blanks and a sign, a 0x / 0b prefix where the base allows it (base 0: by the prefix, a leading 0 octal), the
 * digits by libc strtol (which saturates out of range, as php does).
 */
function __nat_intval_base(mixed $value, int $base): int
{
    if (!is_string($value) || $base === 10) {
        // base 10 is php's numeric-string reading ("1e3" is 1000), not strtol
        return (int)$value;
    }
    $s = ltrim($value, " \t\n\r\v\f");
    $sign = '';
    if ($s !== '' && ($s[0] === '-' || $s[0] === '+')) {
        $sign = $s[0];
        $s = substr($s, 1);
    }
    $p = strtolower(substr($s, 0, 2));
    if (($base === 0 || $base === 2) && $p === '0b') {
        $base = 2;
        $s = substr($s, 2);
    }
    return __nat_c_strtol($sign . $s, int_to_ptr(0), $base);
}

#[\Ffi\Library('c'), \Ffi\Symbol('strtol')]
function __nat_c_strtol(string $s, \Ffi\Ptr $end, #[\Ffi\CType('int')] int $base): int {}

/** php's rad2deg / deg2rad: the same two operations in the same order (ext/standard/math.c). */
function rad2deg(float $num): float
{
    return ($num / M_PI) * 180.0;
}

function deg2rad(float $num): float
{
    return ($num / 180.0) * M_PI;
}

function pi(): float
{
    return M_PI;
}
