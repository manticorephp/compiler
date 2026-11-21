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

/**
 * php's explode(), all three limit forms. The prelude body is the bootstrap twin of an LLVM builtin and has
 * no negative limit (it answers [subject]); a native compile routes `explode` here instead.
 */
function __nat_explode(string $separator, string $string, int $limit = PHP_INT_MAX): array
{
    if ($separator === '') {
        throw new \ValueError('explode(): Argument #1 ($separator) cannot be empty');
    }
    /** @var string[] $parts */
    $parts = [];
    $sl = \strlen($separator);
    $pos = 0;
    $max = $limit > 0 ? $limit : ($limit === 0 ? 1 : PHP_INT_MAX);
    while (\count($parts) < $max - 1) {
        $hit = \strpos($string, $separator, $pos);
        if ($hit === false) {
            break;
        }
        $h = (int)$hit;
        $parts[] = \substr($string, $pos, $h - $pos);
        $pos = $h + $sl;
    }
    $parts[] = \substr($string, $pos);
    if ($limit >= 0) {
        return $parts;
    }
    /** @var string[] $out */
    $out = [];
    $keep = \count($parts) + $limit;
    for ($i = 0; $i < $keep; $i++) {
        $out[] = $parts[$i];
    }
    return $out;
}

/** php's strcspn(): the length of the leading run of bytes NOT in `$characters` (the stdlib has strspn only). */
function strcspn(string $string, string $characters, int $offset = 0, ?int $length = null): int
{
    $n = \strlen($string);
    if ($offset < 0) { $offset = $n + $offset; }
    if ($offset < 0) { $offset = 0; }
    if ($offset > $n) { $offset = $n; }
    if ($length !== null) {
        $end = $length < 0 ? $n + $length : $offset + $length;
        if ($end < $offset) { $end = $offset; }
        if ($end < $n) { $n = $end; }
    }
    $i = $offset;
    while ($i < $n) {
        if (__mask_has_byte($characters, \ord($string[$i]))) { break; }
        $i = $i + 1;
    }
    return $i - $offset;
}

/**
 * unserialize() of null / bool / int / float / string and arrays of them (the LLVM path's codegen builtin
 * `__mc_unser_native`): the value, with {@see __mc_unser_ok} answering 1; anything else (an object, a reference, an
 * unusual spelling, malformed input) answers 0, and the caller's PHP parser takes it.
 */
final class __NatUnser
{
    public static int $ok = 0;
    /** the read position; -1 once the input left the plain subset */
    public static int $p = 0;
}

function __mc_unser_native(string $data): mixed
{
    __NatUnser::$p = 0;
    $v = __nat_unser_val($data, \strlen($data));
    __NatUnser::$ok = __NatUnser::$p > 0 ? 1 : 0;
    return __NatUnser::$ok === 1 ? $v : null;
}

function __mc_unser_ok(): int
{
    return __NatUnser::$ok;
}

/** The value at {@see __NatUnser::$p}, the position moved past it (-1: not in the plain subset). */
function __nat_unser_val(string $s, int $n): mixed
{
    $p = __NatUnser::$p;
    __NatUnser::$p = -1;
    if ($p < 0 || $p + 1 >= $n) {
        return null;
    }
    $t = $s[$p];
    if ($t === 'N') {
        if ($s[$p + 1] === ';') {
            __NatUnser::$p = $p + 2;
        }
        return null;
    }
    if ($s[$p + 1] !== ':') {
        return null;
    }
    $e = \strpos($s, $t === 's' || $t === 'a' ? ':' : ';', $p + 2);
    if ($e === false) {
        return null;
    }
    $e = (int)$e;
    $tok = \substr($s, $p + 2, $e - $p - 2);
    if ($t === 'b' || $t === 'i') {
        if ((string)(int)$tok !== $tok || ($t === 'b' && $tok !== '0' && $tok !== '1')) {
            return null;
        }
        __NatUnser::$p = $e + 1;
        return $t === 'b' ? $tok === '1' : (int)$tok;
    }
    if ($t === 'd') {
        if (!\is_numeric($tok) || \trim($tok) !== $tok) {
            return null;
        }
        __NatUnser::$p = $e + 1;
        return (float)$tok;
    }
    if ($t !== 's' && $t !== 'a') {
        return null;
    }
    $len = (int)$tok;
    if ((string)$len !== $tok || $len < 0) {
        return null;
    }
    if ($t === 's') {
        if ($e + 3 + $len >= $n || $s[$e + 1] !== '"' || $s[$e + 2 + $len] !== '"' || $s[$e + 3 + $len] !== ';') {
            return null;
        }
        __NatUnser::$p = $e + 4 + $len;
        return \substr($s, $e + 2, $len);
    }
    if ($e + 1 >= $n || $s[$e + 1] !== '{') {
        return null;
    }
    __NatUnser::$p = $e + 2;
    $a = [];
    for ($i = 0; $i < $len; $i++) {
        $k = __nat_unser_val($s, $n);
        if (!\is_int($k) && !\is_string($k)) {
            __NatUnser::$p = -1;
            return null;
        }
        $v = __nat_unser_val($s, $n);
        if (__NatUnser::$p < 0) {
            return null;
        }
        $a[$k] = $v;
    }
    $q = __NatUnser::$p;
    if ($q < 0 || $q >= $n || $s[$q] !== '}') {
        __NatUnser::$p = -1;
        return null;
    }
    __NatUnser::$p = $q + 1;
    return $a;
}

/** php's byte-wise `&` (0) `|` (1) `^` (2) `~` (3, `$b` unused) of strings: `|` keeps the longer's tail, `&` / `^` stop at the shorter. */
function __nat_str_bitop(string $a, string $b, int $op): string
{
    $la = \strlen($a);
    if ($op === 3) {
        $out = '';
        for ($i = 0; $i < $la; $i++) {
            $out .= \chr(~\ord($a[$i]) & 0xFF);
        }
        return $out;
    }
    $lb = \strlen($b);
    $n = $la < $lb ? $la : $lb;
    $out = '';
    for ($i = 0; $i < $n; $i++) {
        $x = \ord($a[$i]);
        $y = \ord($b[$i]);
        $out .= \chr($op === 0 ? $x & $y : ($op === 1 ? $x | $y : $x ^ $y));
    }
    if ($op === 1) {
        $out .= $la > $lb ? \substr($a, $n) : \substr($b, $n);
    }
    return $out;
}

/** The LLVM builtin that normalises an erased element to an owned string (preg_grep's elements): php's string conversion. */
function __mir_untag_str(mixed $value): string
{
    return (string)$value;
}
