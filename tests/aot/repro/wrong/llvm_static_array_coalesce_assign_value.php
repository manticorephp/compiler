<?php
// LLVM: the value of self::$arr ??= <mixed> over an array static with no default is the raw buffer word read as a float.
// issue: #862
function table(): mixed { static $n = 0; $n++; return [[768, 879], [1155, 1161 + $n]]; }
class W {
    private static array $tableZero;
    public static function f(int $cp): int {
        self::$tableZero ??= table();
        if ($cp >= self::$tableZero[0][0] && $cp <= self::$tableZero[$ub = \count(self::$tableZero) - 1][1]) { return $ub; }
        return -1;
    }
    private static array $u;
    public static function g(): string { $x = (self::$u ??= table()); return json_encode($x) . json_encode(self::$u); }
}
echo W::f(800), W::f(5), W::f(1162), W::f(1163), "\n";
echo W::g(), W::g(), "\n";
