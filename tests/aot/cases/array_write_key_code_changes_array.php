<?php
// an element write, unset or array_unshift whose key or value runs code that grows, replaces or shares the same array
class D { /** @var int[] */ public array $ids = [1, 2]; /** @var string[] */ public array $names = ['a', 'b']; public array $m = ['x' => [1, 2]]; /** @var int[] */ public static array $st = [1, 2]; }
function grow(D $d): int { for ($i = 0; $i < 100; $i++) { $d->ids[] = $i; } return 1; }
function growN(D $d): string { for ($i = 0; $i < 100; $i++) { $d->names[] = 'n' . $i; } return 'k' . count($d->names); }
function growM(D $d): string { for ($i = 0; $i < 100; $i++) { $d->m['x'][] = $i; } return 'k' . count($d->m); }
function growS(): int { for ($i = 0; $i < 100; $i++) { D::$st[] = $i; } return 1; }
function fresh(D $d): int { $d->ids = [7, 8, 9]; return 1; }
function s(array $a): void { echo count($a), ' ', md5(json_encode($a)), "\n"; }
$d = new D; $d->ids[grow($d)] = 5; s($d->ids);
$d = new D; $d->ids[fresh($d)] = 5; echo json_encode($d->ids), "\n";
$d = new D; $d->ids[grow($d)] += 5; s($d->ids);
$d = new D; $d->ids[grow($d)]++; s($d->ids);
$d = new D; $d->names[growN($d)] = 'v' . count($d->names); s($d->names);
$d = new D; $d->m['x'][growM($d)] = 5; s($d->m);
$d = new D; unset($d->ids[grow($d)]); s($d->ids);
$d = new D; unset($d->ids[fresh($d)]); echo json_encode($d->ids), "\n";
$d = new D; unset($d->names[growN($d)], $d->names[0]); s($d->names);
$d = new D; unset($d->m['x'][growM($d)]); s($d->m);
D::$st[growS()] = 5; s(D::$st);
unset(D::$st[growS()]); s(D::$st);
$d = new D; array_unshift($d->ids, grow($d)); s($d->ids);
$d = new D; array_unshift($d->ids, fresh($d), 4); echo json_encode($d->ids), "\n";
$d = new D; array_unshift($d->names, ...[growN($d)]); s($d->names);
array_unshift(D::$st, growS()); s(D::$st);
$d = new D; array_push($d->ids, grow($d)); s($d->ids);
$d = new D; $d->ids[grow($d)] ??= 6; $d->ids[300 + grow($d)] ??= 6; s($d->ids);
$d = new D; [$d->ids[grow($d)], $d->ids[grow($d)]] = [8, 9]; s($d->ids);
$d = new D; array_splice($d->ids, grow($d), 1); s($d->ids);
/** keeps the array: the store must not write the kept copy */
function keep(array $a): int { static $s = []; $s[] = $a; echo json_encode($s), "\n"; return 0; }
function loc(): void { $a = [1, 2]; $a[1] = 3; $a[keep($a)] = 9; echo json_encode($a), "\n"; keep([]); unset($a[keep($a)]); echo json_encode($a), "\n"; keep([]); array_unshift($a, keep($a)); echo json_encode($a), "\n"; keep([]); }
loc();
function rf(): void { $a = [[1, 2]]; $r = &$a; $g = function () use (&$a): int { $a[0] = [4, 5, 6]; return 1; }; array_unshift($r, [$g()]); echo json_encode($a), "\n"; }
rf();
$a = [1, 2, 3]; $k = function (int $i) use (&$a): int { echo $i, json_encode($a), ' '; return $i; };
// each target after the one before it
unset($a[$k(0)], $a[$k(1)]); echo json_encode($a), "\n";
