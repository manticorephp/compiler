<?php
// @nbe-openssl
// An out-array passed by reference after `$x = []`: the callee's element type types the caller's variable.
$lines = [];
$rc = 0;
$last = exec("printf 'l1\\nl2\\n'", $lines, $rc);
echo $last, " ", count($lines), " ", $rc, " ", $lines[1], "\n";
$desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w']];
$pipes = [];
$p = proc_open('cat', $desc, $pipes);
fwrite($pipes[0], "through cat\n");
fclose($pipes[0]);
echo stream_get_contents($pipes[1]);
fclose($pipes[1]);
echo proc_close($p), "\n";
$pair = [];
socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
echo count($pair), " ", get_debug_type($pair[0]), "\n";
socket_write($pair[0], "ping");
echo socket_read($pair[1], 4), "\n";
