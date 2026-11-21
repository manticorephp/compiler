<?php
// fn_to_ptr(): a PHP function handed to C as a callback (libc qsort), through the native trampoline.
#[\Ffi\Symbol('qsort')]
function c_qsort(\Ffi\Ptr $base, int $n, int $size, \Ffi\Ptr $cmp): void {}
#[\Ffi\Symbol('malloc')]
function c_malloc(int $n): \Ffi\Ptr {}
#[\Ffi\Symbol('free')]
function c_free(\Ffi\Ptr $p): void {}

function cmp_i64(\Ffi\Ptr $a, \Ffi\Ptr $b): int
{
    $x = peek_i64($a, 0);
    $y = peek_i64($b, 0);
    return $x <=> $y;
}

function cmp_throws(\Ffi\Ptr $a, \Ffi\Ptr $b): int
{
    throw new RuntimeException('from the comparator');
}

$xs = [5, -3, 9, 0, 12, 7, -8];
$n = count($xs);
$buf = c_malloc(8 * $n);
foreach ($xs as $i => $v) {
    poke_i64($buf, 8 * $i, $v);
}
c_qsort($buf, $n, 8, fn_to_ptr('cmp_i64'));
$out = [];
for ($i = 0; $i < $n; $i++) {
    $out[] = peek_i64($buf, 8 * $i);
}
echo implode(',', $out), "\n";
try {
    c_qsort($buf, $n, 8, fn_to_ptr('cmp_throws'));
    echo "not reached\n";
} catch (RuntimeException $e) {
    echo 'caught: ', $e->getMessage(), "\n";
}
c_free($buf);
echo "done\n";
