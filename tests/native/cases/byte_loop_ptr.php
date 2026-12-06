<?php
// Byte loops over Ffi\Ptr (indexed ldb / stb), the bounded while step (no overflow check) and the wrapping builtins.
function flip(string $s): string
{
    $n = \strlen($s);
    $out = \__unsafe_str_alloc($n);
    $p = \int_to_ptr(\str_bytes($s));
    $o = \int_to_ptr(\str_bytes($out));
    $i = 0;
    while ($i < $n) {
        $c = \peek_u8($p, $i);
        \poke_i8($o, $i, $c ^ ((int)((\Manticore\wrapping_sub($c, 97) & 0xFFFF) < 26) << 5));
        $i = $i + 1;
    }
    return $out;
}
echo flip("hello, World! zz{"), "\n";
$p = \int_to_ptr(\str_bytes("\xFF\x80\x7F"));
$k = 1;
var_dump(\peek_i8($p, 0), \peek_i8($p, $k), \peek_u8($p, $k + 1));
var_dump(\Manticore\wrapping_add(PHP_INT_MAX, 1) === PHP_INT_MIN, \Manticore\wrapping_mul(PHP_INT_MAX, 3), \Manticore\wrapping_sub(PHP_INT_MIN, 1));
$i = PHP_INT_MAX - 3;
while ($i < PHP_INT_MAX) {
    $i = $i + 1;
}
var_dump($i === PHP_INT_MAX);
function twice(int $i, int $n): int
{
    while ($i < $n) {
        $i = $i + 1;
        $i = $i + 1;
    }
    return $i;
}
try {
    twice(PHP_INT_MAX - 1, PHP_INT_MAX);
} catch (\ArithmeticError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
