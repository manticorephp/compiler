<?php
use function Async\{async, spawn, delay, awaitAny};
// the loser fails only after awaitAny() has returned (the gate opens then), so no timer ordering decides the outcome
try {
    async(function () {
        $gate = new Async\Channel(1);
        $fast = spawn(function () { delay(0.01); return 'fast'; });
        $slow = spawn(function () use ($gate) { $gate->recv(); throw new RuntimeException('loser failed'); });
        echo awaitAny($fast, $slow), "\n";
        $gate->send(true);
        delay(0.1);
        echo "end\n";
    });
} catch (Throwable $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
