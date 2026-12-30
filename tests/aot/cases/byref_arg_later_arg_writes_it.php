<?php
// a by-reference argument whose sibling argument, evaluated after it, writes or rebinds what it refers to
class D { /** @var int[] */ public array $ids = [1, 2]; public array $any = [1, 'x']; public array $n = [1, 2]; public $u = [1, 2]; public mixed $e = ['k' => [1]]; }
function put(array &$x, array $v): int { $x[] = $v; return count($x); }
function cell(mixed &$x, int $v): void { $x = [$v]; }
function ev(D $d, bool $bind): int { if (!$bind) { for ($i = 0; $i < 9; $i++) { $d->ids[] = $i; $d->any[] = $i; $d->n[] = $i; $d->u[] = $i; $d->e['k'][] = $i; } return 1; }
 $z = [7, 8]; $d->ids = &$z; $a = [7, 'q']; $d->any = &$a; $n = [7]; $d->n = &$n; $u = [7]; $d->u = &$u; $e = ['k' => [7]]; $d->e = &$e; return 1; }
function run(D $d, int $k, bool $b): void {
    if ($k === 0) { echo put($d->any, [ev($d, $b)]); }
    if ($k === 1) { echo put($d->n, [ev($d, $b)]); }
    if ($k === 2) { echo put($d->u, [ev($d, $b)]); }
    if ($k === 3) { echo put($d->e['k'], [ev($d, $b)]); }
    if ($k === 4) { cell($d->any, ev($d, $b)); }
    if ($k === 5) { cell($d->u, ev($d, $b)); }
    if ($k === 6) { cell($d->e['k'], ev($d, $b)); }
    if ($k === 7) { echo array_unshift($d->any, ev($d, $b), 'z'); }
    if ($k === 8) { echo array_unshift($d->n, ev($d, $b)); }
    if ($k === 9) { echo array_unshift($d->ids, ev($d, $b)); }
    if ($k === 10) { echo array_push($d->any, ev($d, $b)); }
    if ($k === 11) { echo json_encode(array_splice($d->any, ev($d, $b), 1)); }
    echo json_encode($d), "\n";
}
foreach ([false, true] as $f) { for ($k = 0; $k < 12; $k++) { run(new D, $k, $f); } }
function locals(): void {
    $a = [[1, 2]]; $r = &$a; $g = function () use (&$a): int { $a[0] = [4, 5, 6]; $a[] = 1; return 1; };
    put($r, [$g()]); echo json_encode($a), "\n"; array_unshift($r, $g()); echo json_encode($a), "\n"; array_unshift($a, [$g()]); echo json_encode($a), "\n";
}
locals();
