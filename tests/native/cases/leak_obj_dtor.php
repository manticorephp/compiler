<?php
// Objects with destructors created and dropped in a loop: the registry and the memory stay flat.
final class Tracked
{
    public static int $closed = 0;
    public function __construct(public string $name, public ?Tracked $peer = null) {}
    public function __destruct() { self::$closed++; }
}

function churn(int $n): int
{
    $keep = new Tracked("keep");
    for ($i = 0; $i < $n; $i++) {
        $t = new Tracked("t" . $i, new Tracked("p" . $i));
        if ($i % 5 === 0) {
            $keep = $t;
        }
    }
    return Tracked::$closed;
}

echo churn(1000), "\n";
$m1 = memory_get_peak_usage();
echo churn(200000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
