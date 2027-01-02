<?php

// Native-backend runtime in PHP: php's typed-reference rules (zend_verify_ref_assignable_zval,
// zend_verify_prop_assignable_by_ref) for a reference box that carries type sources (references-m6-plan §10).
// A source is a typed slot's static record [code, nullable, class ids, "C::$p", type] (code 1 int, 2 float, 3 string,
// 4 bool, 5 array, 6 object of class or enum, 7 union: word 16 is its arms [n, record…], each arm a record of code 1–6,
// 8 false, 9 true or 11; 11 intersection: word 16 is its classes [n, record…], each a code-6 record);
// a typed box's word 16 is its source list [n, record…] (RefRuntime::T_ADD).
// The functions below up to __nat_tref_isa are native builtins (LowerClosures::NAT); their bodies only give
// the front end their types.

function __nat_tref_w(int $p, int $off): int { return $p + $off; }
function __nat_tref_s(int $p, int $off): string { return (string)($p + $off); }
function __nat_tref_val(int $box): mixed { return $box === 0 ? [] : $box; }
function __nat_tref_put(int $box, mixed $v): void {}
function __nat_tref_isa(mixed $v, int $r): bool { return $r > 0; }

/** php's zend_zval_value_name. */
function __nat_tref_name(mixed $v): string
{
    if ($v === true) {
        return 'true';
    }
    if ($v === false) {
        return 'false';
    }
    return \get_debug_type($v);
}

/** 1: `$v` is of record `$r`'s type; -1: a scalar php's weak mode may coerce to it; 0: neither. */
function __nat_tref_ok(mixed $v, int $r): int
{
    $code = __nat_tref_w($r, 0);
    if ($v === null) {
        return __nat_tref_w($r, 8) !== 0 ? 1 : 0;
    }
    if ($code === 5) {
        return \is_array($v) ? 1 : 0;
    }
    if ($code === 6) {
        return \is_object($v) && __nat_tref_isa($v, $r) ? 1 : 0;
    }
    if ($code === 11) {
        if (!\is_object($v)) {
            return 0;
        }
        $l = __nat_tref_w($r, 16);
        for ($i = __nat_tref_w($l, 0); $i > 0; $i--) {
            if (!__nat_tref_isa($v, __nat_tref_w($l, 8 * $i))) {
                return 0;
            }
        }
        return 1;
    }
    if ($code === 7) {
        // a union: of one arm's type, else coercible to a scalar arm
        $l = __nat_tref_w($r, 16);
        $weak = 0;
        for ($i = __nat_tref_w($l, 0); $i > 0; $i--) {
            $ok = __nat_tref_ok($v, __nat_tref_w($l, 8 * $i));
            if ($ok === 1) {
                return 1;
            }
            if ($ok < 0) {
                $weak = -1;
            }
        }
        return $weak;
    }
    if (($code === 1 && \is_int($v)) || ($code === 2 && \is_float($v)) || ($code === 3 && \is_string($v)) || ($code === 4 && \is_bool($v))
        || ($code === 8 && $v === false) || ($code === 9 && $v === true)) {
        return 1;
    }
    return \is_int($v) || \is_float($v) || \is_string($v) || \is_bool($v) ? -1 : 0;
}

/** php's weak scalar coercion of `$v` to type code `$code` (zend_verify_weak_scalar_type_hint); undef when it fails. */
function __nat_tref_coerce(mixed $v, int $code): mixed
{
    if ($code === 1) {
        if (\is_bool($v)) {
            return $v ? 1 : 0;
        }
        if (\is_string($v) && !\is_numeric($v)) {
            return __nat_undef();
        }
        $f = (float)$v;
        if (!\is_finite($f) || $f < -9.2233720368547758E18 || $f >= 9.2233720368547758E18) {
            return __nat_undef();
        }
        if ($f !== \floor($f)) {
            // php deprecates the lossy conversion and truncates; a deprecation is an exception here
            throw new TypeError('Implicit conversion from ' . (\is_string($v) ? 'float-string "' . $v . '"' : 'float ' . $v) . ' to int loses precision');
        }
        return (int)$v;
    }
    if ($code === 2) {
        if (\is_string($v) && !\is_numeric($v)) {
            return __nat_undef();
        }
        return (float)$v;
    }
    if ($code === 3) {
        return (string)$v;
    }
    // `false` / `true` alone take no weak coercion (php coerces to bool only for the whole `bool`)
    return $code === 4 ? (bool)$v : __nat_undef();
}

/** {@see __nat_tref_coerce} to record `$r`'s type; a union by php's preference int, float, string, bool (zend_verify_weak_scalar_type_hint). */
function __nat_tref_coerce_r(mixed $v, int $r): mixed
{
    $code = __nat_tref_w($r, 0);
    if ($code !== 7) {
        return __nat_tref_coerce($v, $code);
    }
    $l = __nat_tref_w($r, 16);
    $m = 0;
    for ($i = __nat_tref_w($l, 0); $i > 0; $i--) {
        $m |= 1 << __nat_tref_w(__nat_tref_w($l, 8 * $i), 0);
    }
    if (($m & 2) !== 0) {
        if (($m & 4) !== 0 && \is_string($v)) {
            // int|float and a string: the numeric string's own kind
            if (\is_numeric($v)) {
                return $v + 0;
            }
        } else {
            $t = __nat_tref_coerce($v, 1);
            if (!__nat_is_undef($t)) {
                return $t;
            }
        }
    }
    if (($m & 4) !== 0) {
        $t = __nat_tref_coerce($v, 2);
        if (!__nat_is_undef($t)) {
            return $t;
        }
    }
    if (($m & 8) !== 0) {
        return (string)$v;
    }
    if (($m & 16) !== 0) {
        return (bool)$v;
    }
    return __nat_undef();
}

function __nat_tref_held(mixed $v, int $r): TypeError
{
    return new TypeError('Cannot assign ' . __nat_tref_name($v) . ' to reference held by property ' . __nat_tref_s($r, 24) . ' of type ' . __nat_tref_s($r, 32));
}

/** The value a store through typed box `$box` writes: `$v`, or its coercion agreed by every source (+1). */
function __nat_tref_assign(mixed $v, int $box): mixed
{
    $l = __nat_tref_w($box, 16);
    $n = __nat_tref_w($l, 0);
    $first = 0;
    $co = false;
    $cv = null;
    for ($i = 0; $i < $n; $i++) {
        $r = __nat_tref_w($l, 8 + 8 * $i);
        $ok = __nat_tref_ok($v, $r);
        if ($ok === 0) {
            throw __nat_tref_held($v, $r);
        }
        if ($ok < 0) {
            $t = __nat_tref_coerce_r($v, $r);
            if (__nat_is_undef($t)) {
                throw __nat_tref_held($v, $r);
            }
            if ($first === 0) {
                $first = $r;
                $co = true;
                $cv = $t;
                continue;
            }
            if ($co && $t === $cv) {
                continue;
            }
        } elseif ($first === 0) {
            $first = $r;
            continue;
        } elseif (!$co) {
            continue;
        }
        throw new TypeError('Cannot assign ' . __nat_tref_name($v) . ' to reference held by property ' . __nat_tref_s($first, 24)
            . ' of type ' . __nat_tref_s($first, 32) . ' and property ' . __nat_tref_s($r, 24) . ' of type ' . __nat_tref_s($r, 32)
            . ', as this would result in an inconsistent type conversion');
    }
    return $co ? $cv : $v;
}

/** `++` / `--` through typed box `$box`: an int source stepped past its range raises php's message, else {@see __nat_tref_assign}. */
function __nat_tref_step(mixed $v, int $box): mixed
{
    if (\is_float($v)) {
        // a float result of a step through a box an int source guards: the int overflowed
        $l = __nat_tref_w($box, 16);
        $n = __nat_tref_w($l, 0);
        for ($i = 0; $i < $n; $i++) {
            $r = __nat_tref_w($l, 8 + 8 * $i);
            if (__nat_tref_w($r, 0) === 1) {
                $up = $v > 0;
                throw new TypeError('Cannot ' . ($up ? 'increment' : 'decrement') . ' a reference held by property ' . __nat_tref_s($r, 24)
                    . ' of type ' . __nat_tref_s($r, 32) . ' past its ' . ($up ? 'maximal' : 'minimal') . ' value');
            }
        }
    }
    return __nat_tref_assign($v, $box);
}

/** A store into typed slot of record `$r` the front end retyped to a cell (it coerces int / float / string only): `$v` or its coercion, +1. */
function __nat_tref_prop(mixed $v, int $r): mixed
{
    $ok = __nat_tref_ok($v, $r);
    if ($ok === 1) {
        return $v;
    }
    $t = $ok < 0 ? __nat_tref_coerce_r($v, $r) : __nat_undef();
    if (__nat_is_undef($t)) {
        throw new TypeError('Cannot assign ' . __nat_tref_name($v) . ' to property ' . __nat_tref_s($r, 24) . ' of type ' . __nat_tref_s($r, 32));
    }
    return $t;
}

/** A nested write through typed box `$box` holding null: every source must take the array it would become. */
function __nat_tref_init(int $box): void
{
    $l = __nat_tref_w($box, 16);
    $n = __nat_tref_w($l, 0);
    for ($i = 0; $i < $n; $i++) {
        $r = __nat_tref_w($l, 8 + 8 * $i);
        if (__nat_tref_ok([], $r) !== 1) {
            throw new TypeError('Cannot auto-initialize an array inside a reference held by property ' . __nat_tref_s($r, 24) . ' of type ' . __nat_tref_s($r, 32));
        }
    }
}

/** `$o->p = &$x` (record `$r`): the reference's value must suit the property (coerced in place when it has no sources yet). */
function __nat_tref_bind(int $box, int $r): void
{
    $v = __nat_tref_val($box);
    $ok = __nat_tref_ok($v, $r);
    if ($ok === 1) {
        return;
    }
    $t = $ok < 0 ? __nat_tref_coerce_r($v, $r) : __nat_undef();
    if ((__nat_tref_w($box, -8) & -0xFFFFFFF1) === 0x7E66000000000009) {
        if (!__nat_is_undef($t)) {
            $first = __nat_tref_w(__nat_tref_w($box, 16), 8);
            throw new TypeError('Reference with value of type ' . \get_debug_type($v) . ' held by property ' . __nat_tref_s($first, 24)
                . ' of type ' . __nat_tref_s($first, 32) . ' is not compatible with property ' . __nat_tref_s($r, 24) . ' of type ' . __nat_tref_s($r, 32));
        }
    } elseif (!__nat_is_undef($t)) {
        __nat_tref_put($box, $t);
        return;
    }
    throw new TypeError('Cannot assign ' . __nat_tref_name($v) . ' to property ' . __nat_tref_s($r, 24) . ' of type ' . __nat_tref_s($r, 32));
}
