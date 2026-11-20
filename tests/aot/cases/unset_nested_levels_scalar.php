<?php
// nested unset without ArrayAccess classes: scalar and string levels raise php's Errors
function t(callable $f) { try { $f(); echo "ok\n"; } catch (\Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; } }
function u3($c) { unset($c['a']['b']['c']); }
function u4($c) { unset($c['a']['b']['c']['d']); }
function u3s($c) { unset($c['a']['b']['k']['x']); }
function u3k($c, $k) { unset($c['a']['b'][$k]['x']); }
function u2k($s, $k) { unset($s[$k]['x']); }
function u2c0($s) { unset($s[0]['x']); }
function u2c1($s) { unset($s['1']['x']); }
function u2c2($s) { unset($s['k']['x']); }
function u2c3($s) { unset($s['1.5']['x']); }
function u2c4($s) { unset($s[' 2']['x']); }
function u2c5($s) { unset($s['0x1']['x']); }
function u2c6($s) { unset($s['']['x']); }
function u2i($s) { unset($s[0][1]); }
function u3v($c) { unset($c['a']['b']['c']); var_dump($c); }
t(function () { u3(['a' => ['b' => 5]]); });
t(function () { u4(['a' => ['b' => 5]]); });
t(function () { u4(['a' => ['b' => true]]); });
t(function () { u3(['a' => ['b' => 'str']]); });
t(function () { u3k(['a' => ['b' => 'str']], 0); });
t(function () { u3s(['a' => ['b' => 'str']]); });
t(function () { u2c0('hello'); });
t(function () { u2c1('hello'); });
t(function () { u2c2('hello'); });
t(function () { u2c3('hello'); });
t(function () { u2c4('hello'); });
t(function () { u2c5('hello'); });
t(function () { u2c6('hello'); });
t(function () { u2i('hello'); });
t(function () { u3(['a' => ['b' => null]]); });
t(function () { u3v(['a' => ['b' => ['c' => 1, 'd' => 2]]]); });
