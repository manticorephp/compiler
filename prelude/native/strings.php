<?php

// Native-backend runtime in PHP: string builtins without a stdlib twin (see math.php).

/** `implode` over any element type (the native builtin covers string elements inline); `implode($array)` too. */
function __nat_implode(mixed $separator, mixed $array = null): string
{
    if ($array === null) {
        if (!\is_array($separator)) {
            throw new \TypeError('implode(): If argument #1 ($separator) is of type string, argument #2 ($array) must be of type array, null given');
        }
        $array = $separator;
        $separator = '';
    } elseif (!\is_array($array)) {
        throw new \TypeError('implode(): Argument #2 ($array) must be of type ?array, ' . \get_debug_type($array) . ' given');
    }
    $separator = (string)$separator;
    $out = '';
    $first = true;
    foreach ($array as $v) {
        if (!$first) {
            $out .= $separator;
        }
        $first = false;
        // an int / float appends its digits in place (no temp string per element)
        if (\is_int($v)) {
            $out .= $v;
        } elseif (\is_float($v)) {
            $out .= $v;
        } else {
            $out .= (string)$v;
        }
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
        throw new \ValueError('explode(): Argument #1 ($separator) must not be empty, use str_split() to split a string into characters');
    }
    /** @var string[] $parts */
    $parts = [];
    $sl = \strlen($separator);
    $n = \strlen($string);
    $p = \Runtime\Unsafe\addr($string);
    $q = \Runtime\Unsafe\addr($separator);
    $left = ($limit > 0 ? $limit : ($limit === 0 ? 1 : PHP_INT_MAX)) - 1;
    $pos = 0;
    $byte = $sl === 1 ? \Runtime\Unsafe\load_u8($q, 0) : -1;
    while ($left > 0) {
        $at = \Runtime\Unsafe\offset($p, $pos);
        $h = $byte >= 0 ? \Runtime\Unsafe\find_byte($at, $n - $pos, $byte) : \Runtime\Unsafe\find($at, $n - $pos, $q, $sl);
        if ($h < 0) {
            break;
        }
        $parts[] = \Runtime\Unsafe\str_from($at, $h);
        $pos = $pos + $h + $sl;
        $left = $left - 1;
    }
    $parts[] = \Runtime\Unsafe\str_from(\Runtime\Unsafe\offset($p, $pos), $n - $pos);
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
    return __mc_span($string, $characters, $offset, $n, false) - $offset;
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

/** php's int operand of a bitwise operator over mixed values: a numeric string / float / bool / null as an int, else its TypeError. */
function __nat_bitop_int(mixed $v, string $sym, mixed $a, mixed $b): int
{
    if (\is_int($v)) {
        return $v;
    }
    if (\is_float($v) || \is_bool($v) || $v === null || (\is_string($v) && \is_numeric($v))) {
        return (int)$v;
    }
    throw new TypeError('Unsupported operand types: ' . \get_debug_type($a) . ' ' . $sym . ' ' . \get_debug_type($b));
}

/** `$a & | ^ $b` (0 1 2) over mixed values: byte-wise when both are strings, else over ints. */
function __nat_cell_bitop(mixed $a, mixed $b, int $op): mixed
{
    if (\is_string($a) && \is_string($b)) {
        return __nat_str_bitop($a, $b, $op);
    }
    $sym = $op === 0 ? '&' : ($op === 1 ? '|' : '^');
    $x = __nat_bitop_int($a, $sym, $a, $b);
    $y = __nat_bitop_int($b, $sym, $a, $b);
    return $op === 0 ? $x & $y : ($op === 1 ? $x | $y : $x ^ $y);
}

/** `~$a` over a mixed value: byte-wise for a string, else of its int (php's TypeError for null / bool / array / object). */
function __nat_cell_bitnot(mixed $a): mixed
{
    if (\is_string($a)) {
        return __nat_str_bitop($a, '', 3);
    }
    if (\is_int($a)) {
        return ~$a;
    }
    if (\is_float($a)) {
        return ~(int)$a;
    }
    throw new TypeError('Cannot perform bitwise not on ' . (\is_bool($a) ? ($a ? 'true' : 'false') : \get_debug_type($a)));
}

/** The LLVM builtin that normalises an erased element to an owned string (preg_grep's elements): php's string conversion. */
function __mir_untag_str(mixed $value): string
{
    return (string)$value;
}

/** `sprintf(...$parts)` ({@see \Compile\Native\LowerBuiltins}): the format is the pack's first element, as php unpacks it. */
function __nat_sprintf_pack(array $parts): string
{
    if ($parts === []) {
        throw new \ArgumentCountError('sprintf() expects at least 1 argument, 0 given');
    }
    $format = \array_shift($parts);
    return \vsprintf((string)$format, $parts);
}
