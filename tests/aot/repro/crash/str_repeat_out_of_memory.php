<?php
// str_repeat() and str_pad() to a length no allocation can serve write through a null buffer (SIGSEGV) instead of ending with a memory error
// issue: #1069
function child(callable $f): string
{
    $pid = pcntl_fork();
    if ($pid === 0) {
        $f();
        exit(0);
    }
    pcntl_waitpid($pid, $status);
    return pcntl_wifsignaled($status) ? 'signal ' . pcntl_wtermsig($status) : 'exit ' . pcntl_wexitstatus($status);
}
$n = $argc > 5 ? 3 : PHP_INT_MAX;
echo 'str_pad ', child(fn() => strlen(str_pad('abc', $n))), "\n";
echo 'str_repeat ', child(fn() => strlen(str_repeat('ab', intdiv($n, 4)))), "\n";
