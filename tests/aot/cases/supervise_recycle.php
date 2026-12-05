<?php
// MANTICORE-ONLY (no php oracle). A worker that exits with Supervisor::RECYCLE is
// restarted AT ONCE (no crash backoff): 5 retirements through a crash backoff
// would take 0.1+0.2+0.4+0.8+1.6 = 3.1 s; recycled they take well under 2 s. The
// 6th life exits 0, which is not restarted, so supervise() returns.
$f = sys_get_temp_dir() . '/mc_sup_recycle_' . getmypid();
file_put_contents($f, '');
$start = microtime(true);
\Process\supervise(1, function (int $i) use ($f): void {
    file_put_contents($f, 'x', FILE_APPEND);
    if (strlen((string)file_get_contents($f)) <= 5) {
        exit(\Process\Supervisor::RECYCLE);
    }
});
$elapsed = microtime(true) - $start;
echo 'lives: ', strlen((string)file_get_contents($f)), "\n";
echo $elapsed < 2.0 ? "fast\n" : "slow\n";
@unlink($f);
