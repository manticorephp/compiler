<?php
// native_watchdog.php BIN OUT ERR: run BIN (stdin /dev/null) under a 60 s / 2 GB RSS watchdog (tools/native_refusals.sh), exit with child's rc (137 on kill)
[$_, $bin, $out, $err] = $argv;
$p = proc_open([$bin], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes);
$t0 = microtime(true);
while (true) {
    $s = proc_get_status($p);
    if (!$s['running']) { exit($s['exitcode']); }
    $rss = (int) trim((string) shell_exec('ps -o rss= -p ' . $s['pid']));
    if ($rss > 2000000 || microtime(true) - $t0 > 60) { proc_terminate($p, 9); fwrite(STDERR, "WATCHDOG rss=$rss\n"); exit(137); }
    usleep(50000);
}
