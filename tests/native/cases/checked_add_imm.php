<?php
// A checked add / sub of a small constant (an immediate in `ovf`) at both ends of the int range, also inlined into a caller.
function up(int $x): int { return $x + 4095; }
function down(int $x): int { return $x - 4095; }
function negUp(int $x): int { return $x + -7; }
function negDown(int $x): int { return $x - -7; }
function wide(int $x): int { return $x + 4096; }
function show(string $n, callable $f, int $x): void
{
    try {
        $r = $f($x);
        echo $n, ' ', $r, "\n";
    } catch (\ArithmeticError $e) {
        echo $n, ' ', $e->getMessage(), "\n";
    }
}
foreach ([0, PHP_INT_MAX - 4095, PHP_INT_MAX - 4094, PHP_INT_MIN + 4095, PHP_INT_MIN + 4094, PHP_INT_MIN + 6, PHP_INT_MAX - 6] as $x) {
    show('up', fn(int $v): int => up($v), $x);
    show('down', fn(int $v): int => down($v), $x);
    show('negUp', fn(int $v): int => negUp($v), $x);
    show('negDown', fn(int $v): int => negDown($v), $x);
    show('wide', fn(int $v): int => wide($v), $x);
}
function bounded(int $n): int
{
    $s = 0;
    for ($i = 0; $i < 10; $i++) {
        $s = $s + down(up($i & 7)) + $n;
    }
    return $s;
}
echo bounded(2), "\n";
