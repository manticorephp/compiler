<?php
// `$empty + [literal]` answers the literal itself: a frame-local (arena) one must not leave with the return value.
function opts(int $mode, array $o = []): array { return $o + [3 => $mode]; }
function left(int $mode, array $o = []): array { return [3 => $mode] + $o; }
function show(?array $o = null): void { foreach ($o ?? [] as $k => $v) { echo $k, '=', $v, ' '; } echo "\n"; }
$f = $argc > 9 ? 'left' : 'opts';
$g = $argc > 9 ? 'opts' : 'left';
$a = $f(1);
$b = $f(2);
$c = $g(3);
$d = $f(4, [5 => 'x']);
$e = $g(5, [5 => 6]);
$h = opts(7);
$i = left(8);
show($a); show($b); show($c); show($d); show($e); show($h); show($i);
