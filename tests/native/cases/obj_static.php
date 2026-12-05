<?php
// Static properties (int / float / string / bool / object), static methods, class constants, self::.
final class Counter
{
    const START = 10;
    const STEP = 3;
    const NAME = "ctr";
    public static int $n = self::START;
    public static float $avg = 0.25;
    public static string $last = "none";
    public static bool $on = false;
    public static ?Counter $inst = null;
    public int $id = 0;

    public static function tick(): int
    {
        self::$n += self::STEP;
        self::$last = self::NAME . self::$n;
        self::$on = !self::$on;
        return self::$n;
    }

    public static function get(): Counter
    {
        if (self::$inst === null) {
            self::$inst = new Counter();
            self::$inst->id = 42;
        }
        return self::$inst;
    }

    public static function mean(float $x): float
    {
        self::$avg = (self::$avg + $x) / 2;
        return self::$avg;
    }
}

echo Counter::$n, " ", Counter::$last, " ", Counter::$on ? "on" : "off", " ", Counter::$avg, "\n";
echo Counter::tick(), " ", Counter::tick(), " ", Counter::$last, " ", Counter::$on ? "on" : "off", "\n";
echo Counter::mean(1.0), " ", Counter::mean(2), "\n";
echo Counter::get()->id, " ", Counter::get() === Counter::get() ? "same" : "diff", "\n";
$c = Counter::get();
$c->id++;
echo Counter::$inst->id, " ", Counter::START + Counter::STEP, " ", Counter::NAME, "\n";
for ($i = 0; $i < 1000; $i++) {
    Counter::$last = "v" . $i;
}
echo Counter::$last, "\n";
Counter::$inst = null;
echo Counter::$inst === null ? "cleared" : "kept", "\n";
