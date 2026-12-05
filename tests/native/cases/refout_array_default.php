<?php
// A by-ref `array` parameter with no element type and a default (`pcntl_waitpid(..., &$resource_usage = [])`): the
// omitted argument is a temp both sides agree is an array of cells.
$pid = pcntl_fork();
if ($pid === 0) { exit(3); }
$r = pcntl_waitpid($pid, $st);
var_dump($r === $pid, pcntl_wifexited($st), pcntl_wexitstatus($st));
