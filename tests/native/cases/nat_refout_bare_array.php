<?php
// @nbe-openssl
// A `#[RefOut] array &$pair` (bare `array`, erased) is an out-ARRAY: its caller's variable is initialised `[]` and
// typed as the cell array the callee fills, not as a scalar out-param.
$pair = [];
$ok = socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
var_dump($ok, count($pair));
socket_write($pair[0], "ping");
$a = '';
socket_recv($pair[1], $a, 4, 0);
var_dump($a);
socket_close($pair[0]);
socket_close($pair[1]);
