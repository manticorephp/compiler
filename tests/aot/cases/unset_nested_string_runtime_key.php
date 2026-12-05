<?php
// nested unset of a string level with a key read at run time: an integer-led key "Cannot use string offset as an
// array", any other "Cannot unset string offsets"; a computed key is evaluated once and goes through the same tests
function t(callable $f) { try { $f(); echo "ok\n"; } catch (\Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; } }
function u2k($s, $k) { unset($s[$k]['x']); }
function u2s(string $k) { $s = ['a' => 'hello']; unset($s['a'][$k]['x']); }
$n = 0;
function key_of(string $k): string { global $n; $n++; return $k; }
function u2f($s, string $k) { unset($s[key_of($k)]['x']); }
foreach ([0, '1', 'k', '1.5', ' 2', '0x1', '', '12abc', '1e3', '-7', '99999999999999999999'] as $k) {
    t(function () use ($k) { u2k('hello', $k); });
}
foreach (['3', 'z'] as $k) {
    t(function () use ($k) { u2s($k); });
    t(function () use ($k) { u2f('hello', $k); });
}
echo $n, "\n";
