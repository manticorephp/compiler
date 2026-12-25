<?php
// A variable captured by reference and passed on to a by-reference parameter is read back as garbage.
// issue: #1109
function set(&$e): void { $e = 1; }
function show(&$e): void { var_dump($e); }
$d = 99;
$g = function () use (&$d) { set($d); };
$g();
var_dump($d);
$o = [];
$k = function () use (&$o) { show($o); };
$k();
