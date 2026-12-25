<?php

// Native-backend runtime in PHP: php-exact bodies for builtins whose stdlib twin only calls the LLVM builtin
// (`function is_numeric($v) { return \is_numeric($v); }` would call itself natively). See math.php.

function gettype(mixed $value): string
{
    if (\is_null($value)) {
        return 'NULL';
    }
    if (\is_bool($value)) {
        return 'boolean';
    }
    if (\is_int($value)) {
        return 'integer';
    }
    if (\is_float($value)) {
        return 'double';
    }
    if (\is_string($value)) {
        return 'string';
    }
    if (\is_array($value)) {
        return 'array';
    }
    if ($value instanceof \Resource) {
        // a stream / socket handle is an object natively, a resource to php (prelude/resource.php)
        return $value->closed ? 'resource (closed)' : 'resource';
    }
    return 'object';
}

function get_debug_type(mixed $value): string
{
    if (\is_null($value)) {
        return 'null';
    }
    if (\is_bool($value)) {
        return 'bool';
    }
    if (\is_int($value)) {
        return 'int';
    }
    if (\is_float($value)) {
        return 'float';
    }
    if (\is_string($value)) {
        return 'string';
    }
    if (\is_array($value)) {
        return 'array';
    }
    if ($value instanceof \Resource) {
        return $value->closed ? 'resource (closed)' : 'resource (' . $value->type . ')';
    }
    return \get_class($value);
}

/** php 8's numeric string: optional surrounding whitespace, a sign, digits with an optional fraction, an exponent. */
function is_numeric(mixed $value): bool
{
    if (\is_int($value) || \is_float($value)) {
        return true;
    }
    if (!\is_string($value)) {
        return false;
    }
    $s = (string)$value;
    $n = \strlen($s);
    $i = 0;
    while ($i < $n && __nat_is_ws(\ord($s[$i]))) {
        $i++;
    }
    if ($i < $n && ($s[$i] === '+' || $s[$i] === '-')) {
        $i++;
    }
    $digits = 0;
    while ($i < $n && \ord($s[$i]) >= 48 && \ord($s[$i]) <= 57) {
        $i++;
        $digits++;
    }
    if ($i < $n && $s[$i] === '.') {
        $i++;
        while ($i < $n && \ord($s[$i]) >= 48 && \ord($s[$i]) <= 57) {
            $i++;
            $digits++;
        }
    }
    if ($digits === 0) {
        return false;
    }
    if ($i < $n && ($s[$i] === 'e' || $s[$i] === 'E')) {
        $j = $i + 1;
        if ($j < $n && ($s[$j] === '+' || $s[$j] === '-')) {
            $j++;
        }
        $ed = 0;
        while ($j < $n && \ord($s[$j]) >= 48 && \ord($s[$j]) <= 57) {
            $j++;
            $ed++;
        }
        if ($ed === 0) {
            return false;
        }
        $i = $j;
    }
    while ($i < $n && __nat_is_ws(\ord($s[$i]))) {
        $i++;
    }
    return $i === $n;
}

function __nat_is_ws(int $c): bool
{
    return $c === 32 || $c === 9 || $c === 10 || $c === 13 || $c === 11 || $c === 12;
}

function dechex(int $num): string
{
    if ($num === 0) {
        return '0';
    }
    $hex = '0123456789abcdef';
    $out = '';
    while ($num !== 0) {
        $out = $hex[$num & 15] . $out;
        $num = ($num >> 4) & 0x0FFFFFFFFFFFFFFF;
    }
    return $out;
}

function addslashes(string $string): string
{
    $n = \strlen($string);
    // '1' for NUL " ' \ , '0' for every other byte value, 16 per row
    $special = '1000000000000000' . '0000000000000000' . '0010000100000000' . '0000000000000000'
        . '0000000000000000' . '0000000000001000' . '0000000000000000' . '0000000000000000'
        . '0000000000000000' . '0000000000000000' . '0000000000000000' . '0000000000000000'
        . '0000000000000000' . '0000000000000000' . '0000000000000000' . '0000000000000000';
    $p = \Runtime\Unsafe\addr($string);
    $t = \Runtime\Unsafe\addr($special);
    $extra = 0;
    for ($i = 0; $i < $n; $i = $i + 1) {
        $extra = $extra + (\Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i)) - 48);
    }
    if ($extra === 0) { return $string; }
    $out = \Runtime\Unsafe\str_alloc($n + $extra);
    $o = \Runtime\Unsafe\addr($out);
    $w = 0;
    for ($i = 0; $i < $n; $i = $i + 1) {
        $c = \Runtime\Unsafe\load_u8($p, $i);
        if (\Runtime\Unsafe\load_u8($t, $c) !== 48) {
            \Runtime\Unsafe\store_u8($o, $w, 92);
            $w = $w + 1;
            if ($c === 0) { $c = 48; }
        }
        \Runtime\Unsafe\store_u8($o, $w, $c);
        $w = $w + 1;
    }
    return $out;
}

/**
 * json_encode's object hook (a codegen builtin on the LLVM path): what jsonSerialize() returns, a backed enum's
 * value, a date's public state (`__mcJson`), else the value. A pure enum is JSON_ERROR_NON_BACKED_ENUM (0 in its
 * place, php's partial output).
 */
function __mc_json_ser(mixed $v): mixed
{
    if ($v instanceof JsonSerializable) {
        return $v->jsonSerialize();
    }
    if ($v instanceof BackedEnum) {
        // read off the case's property view: a case held in a cell has no slot to name
        $d = (array)$v;
        return $d['value'];
    }
    if ($v instanceof UnitEnum) {
        \__mc_json_err(11);
        return 0;
    }
    if ($v instanceof DateTime || $v instanceof DateTimeImmutable || $v instanceof DateTimeZone || $v instanceof DateInterval) {
        return $v->__mcJson();
    }
    return $v;
}
