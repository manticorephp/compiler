<?php
// @nbe-check
// a fresh temporary (an omitted `&$m = []` default, a call's result) at a by-ref param: the caller drops what the
// callee left in the temp, never the temp's address
final class Box { public function __construct(public int $v) {} }
function fill(string $s, ?array &$m = []): int { $m = [$s, $s . '!']; return \count($m); }
function bump(mixed &$x): string { $r = \is_object($x) ? (string)$x->v : (\is_array($x) ? (string)\count($x) : (string)$x); $x = 'w'; return $r; }
function mk(int $v): Box { return new Box($v); }
function arr(int $n): array { return \range(1, $n); }
function str(string $s): string { return $s . 'z'; }
function run(string $d): string
{
    $n = fill($d);
    $p = \preg_match('/^xn--/', $d) ? 'ascii' : 'unicode';
    return $n . ' ' . $p . ' ' . @bump(mk(7)) . ' ' . @bump(arr(3)) . ' ' . @bump(str($d));
}
for ($i = 0; $i < 3; $i++) {
    echo run('xn--a'), ' ', run('b'), "\n";
}
