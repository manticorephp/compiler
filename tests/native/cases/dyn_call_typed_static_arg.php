<?php
final class C {
    private static int $n = 5;
    private static float $f = 1.5;
    public static function run(callable $f): void {
        $f(self::$n);
        $f(self::$f);
    }
    public static function dump(): void { var_dump(self::$n, self::$f); }
}
function bump(&$x) { if (is_int($x)) { $x++; } else { $x *= 2; } }
function peek($x) { return $x; }
C::run('peek');
C::dump();
C::run('bump');
C::dump();
