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
