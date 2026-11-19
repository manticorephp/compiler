<?php
// @nbe-openssl
// Async timers (superset: no php oracle, expected written by hand = the LLVM path's output): three tasks sleeping
// 30 / 10 / 20 ms through delay() and usleep() finish shortest first; awaitAll keeps spawn order.
use function Async\async;
use function Async\spawn;
use function Async\delay;
use function Async\awaitAll;

$r = async(function (): array {
    $a = spawn(function (): string { delay(0.03); echo "a done\n"; return 'a'; });
    $b = spawn(function (): string { delay(0.01); echo "b done\n"; return 'b'; });
    $c = spawn(function (): string { usleep(20000); echo "c done\n"; return 'c'; });
    /** @var string[] $res */
    $res = awaitAll($a, $b, $c);
    return $res;
});
echo implode(',', $r), "\n";
