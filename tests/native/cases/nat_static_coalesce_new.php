<?php
final class A { public int $n = 0; public function sel(int $x): int { return $x + ++$this->n; } }
final class B { public int $n = 0; public function sel(int $x): int { return $x + 2 * ++$this->n; } }
final class P {
    private static ?A $a = null;
    private static ?B $b = null;
    public static bool $x = false;
    public static function go(int $v): int {
        return self::$x ? (self::$b ??= new B())->sel($v) : (self::$a ??= new A())->sel($v);
    }
}
$s = 0;
for ($i = 0; $i < 1000; $i++) { $s += P::go($i); P::$x = !P::$x; }
echo $s, "\n";
