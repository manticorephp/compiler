<?php
function show(mixed $v): string {
    if ($v === null) return "null";
    if (is_bool($v)) return $v ? "true" : "false";
    if (is_string($v)) return "'" . $v . "'";
    if (is_int($v)) return "int(" . $v . ")";
    if (is_array($v)) return "array";
    return "float(" . $v . ")";
}
class Reg {
    public static mixed $m = null;
    public static ?int $count = null;
    public static int|float $num = 1.5;
    public static mixed $s = "init";
    public static mixed $b = true;
    public static mixed $i = 7;
    public static mixed $arr = [];
    public static function bump(): int|float { self::$num = self::$num + 1; return self::$num; }
    public static function tick(): void { if (self::$count === null) { self::$count = 0; } self::$count++; }
}
echo show(Reg::$m), show(Reg::$count), show(Reg::$num), show(Reg::$s), show(Reg::$b), show(Reg::$i), show(Reg::$arr), "\n";
Reg::$m = "hello"; Reg::$m = Reg::$m . " world"; echo show(Reg::$m), "\n";
Reg::$m = 12; echo show(Reg::$m), "\n";
Reg::$m = [1, 2]; echo show(Reg::$m), "\n";
Reg::$m = 2.5; echo show(Reg::$m), "\n";
Reg::$m = null; echo show(Reg::$m), "\n";
echo show(Reg::bump()), show(Reg::bump()), "\n";
Reg::tick(); Reg::tick(); Reg::tick(); echo show(Reg::$count), "\n";
Reg::$s = Reg::$s . "!"; echo show(Reg::$s), "\n";
Reg::$i = Reg::$i * 3; echo show(Reg::$i), "\n";
Reg::$m = PHP_INT_MAX; Reg::$m = Reg::$m + 1; echo show(Reg::$m), "\n";
