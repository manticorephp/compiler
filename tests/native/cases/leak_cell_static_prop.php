<?php
// A cell static property overwritten with strings, arrays and BIGINTs drops what it held.
class Box {
    public static mixed $v = "start";
    public static function set(int $i): void {
        $r = $i % 3;
        if ($r === 0) { self::$v = "s" . $i; }
        elseif ($r === 1) { self::$v = [$i, "x" . $i]; }
        else { self::$v = PHP_INT_MAX - $i; }
    }
}
function run(int $n): int {
    $t = 0;
    for ($i = 0; $i < $n; $i++) {
        Box::set($i);
        Box::$v = Box::$v;
        if (is_array(Box::$v)) { $t = $t + 1; }
    }
    return $t;
}
echo run(999), "\n";
$m1 = memory_get_peak_usage();
echo run(150000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
