<?php
// An object returned from a spawned task and read through await() is never freed (200k tasks grow peak RSS ~27 MB).
// issue: #769
use function Async\async;
use function Async\spawn;
final class P { public function __construct(public string $s) {} }
function rt(int $n): int {
    return async(function () use ($n): int {
        $sum = 0;
        for ($i = 0; $i < $n; $i++) {
            $t = spawn(fn(int $k): P => new P('v' . $k), $i);
            $sum += strlen($t->await()->s);
        }
        return $sum;
    });
}
rt(20000);
$m0 = memory_get_peak_usage();
rt(200000);
$mb = (memory_get_peak_usage() - $m0) >> 20;
fwrite(STDERR, "grew {$mb} MB\n");
echo $mb < 4 ? "flat\n" : "LEAK\n";
