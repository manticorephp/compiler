<?php
class A { public array $l = [1, 2, 3]; public array $m = [4]; }
function mk(array &$log): A { $log[] = 'mk'; return new A; }
function nm(array &$log): string { $log[] = 'nm'; return 'l'; }
function f(): void {
    $log = [];
    foreach (mk($log)->{nm($log)} as &$v) { echo $v++, ' '; }
    echo implode(',', $log), "\n";
    $a = new A;
    foreach ([1, 2] as $r) {
        foreach ($a->{'l'} as &$x) { if ($x === 2) { continue 2; } $x += 10; }
    }
    $b = clone $a; $b->l = []; echo json_encode($a), "\n";
    while (true) { foreach (['l', 'm'] as $n) { foreach ($a->$n as &$y) { $y = 0; break 3; } } }
    $b = clone $a; $b->l = []; echo json_encode($a), "\n";
    foreach ($a->{'l'} as $k => &$z) { if ($k === 0) { $a->l[] = 99; unset($a->l[1]); } $z = "$z."; }
    unset($z); echo json_encode($a), "\n";
}
f();
