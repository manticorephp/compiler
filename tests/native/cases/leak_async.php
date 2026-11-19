<?php
// @nbe-openssl
// (superset: expected by hand) The scheduler in a hot loop keeps memory flat: 200k tasks spawned and awaited (values, exceptions, cancellation,
// short sleeps on the timer heap) inside one async() run, then 2k async() runs of their own.
use function Async\async;
use function Async\spawn;
use function Async\delay;

final class Payload { public function __construct(public string $s) {} }

function round_trip(int $n): int
{
    return async(function () use ($n): int {
        $sum = 0;
        for ($i = 0; $i < $n; $i++) {
            $t = spawn(fn(int $k): Payload => new Payload('v' . $k), $i);
            $sum += strlen($t->await()->s);
            $e = spawn(function (int $k): int { throw new RuntimeException('e' . $k); }, $i);
            try { $e->await(); } catch (RuntimeException $x) { $sum += strlen($x->getMessage()); }
            if ($i % 1000 === 0) {
                $d = spawn(function (): int { delay(0.0001); return 1; });
                $sum += $d->await();
            }
        }
        return $sum;
    });
}

$warm = round_trip(20000);
$m0 = memory_get_peak_usage();
$total = round_trip(200000);
for ($j = 0; $j < 2000; $j++) {
    $total += round_trip(1);
}
$m1 = memory_get_peak_usage();
echo $warm, ' ', $total, "\n";
echo ($m1 - $m0 < 4 * 1024 * 1024) ? "flat\n" : 'grew ' . ($m1 - $m0) . "\n";
