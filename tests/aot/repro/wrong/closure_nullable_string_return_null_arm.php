<?php
// A closure declared `: ?string` whose ternary returns null on one arm answers "" instead of null.
// issue: #914
$f = fn(string $s): ?string => $s === 'z' ? null : $s;
var_dump($f('z'));
$g = function (string $s): ?string { return $s === 'z' ? null : $s; };
var_dump($g('z'));
