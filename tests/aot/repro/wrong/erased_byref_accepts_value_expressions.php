<?php
// A nullsafe read, a multi-argument isset() and an empty() of an element are accepted by a by-reference parameter of an erased callable.
// issue: #1035
class P { public int $p = 1; }
function try_(string $what, callable $call): void {
    try { $call(); echo $what, ": accepted\n"; } catch (Error $e) { echo $what, ': ', get_class($e), "\n"; }
}
$f = ['f' => function (&$x) { $x = 9; }]['f'];
$o = new P; $a = [1]; $b = 2;
try_('nullsafe', function () use ($f, $o) { $f($o?->p); });
try_('isset', function () use ($f, $a, $b) { $f(isset($a[0], $b)); });
try_('empty', function () use ($f, $a) { $f(empty($a[0])); });
