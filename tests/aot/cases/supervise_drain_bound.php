<?php
// MANTICORE-ONLY (no php oracle). A shutdown is bounded: a worker that ignores
// SIGTERM is killed (SIGKILL) `$drain` seconds after the supervisor was told to
// stop, and supervise() then returns instead of waiting for it for ever.
$sup = pcntl_fork();
if ($sup === 0) {
    \Process\supervise(1, function (int $i): void {
        pcntl_signal(SIGTERM, SIG_IGN);
        sleep(60);
    }, 1.0);
    exit(0);
}
usleep(500000);
$t = microtime(true);
posix_kill($sup, SIGTERM);
$status = 0;
pcntl_waitpid($sup, $status);
$took = microtime(true) - $t;
echo 'supervisor exit: ', pcntl_wexitstatus($status), "\n";
echo $took >= 0.8 && $took < 10.0 ? "bounded\n" : 'BAD ' . $took . "\n";
