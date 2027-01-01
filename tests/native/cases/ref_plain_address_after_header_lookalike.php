<?php
// @nbe-check
// A word that looks like a reference box header lies before a plain property, element or frame slot: no box is read there.
class P { public int $h = 0x7E66000000000018; public mixed $m = 1; public int $h2 = 0x7E66000000000058; public int $n = 3;
    public int $h3 = 0x7E66000000000018; public array $a = [1, [2]]; public int $h4 = 0x7E66000000000018; public ?array $q = null;
    public int $h5 = 0x7E66000000000048; public string $s = 's'; public int $h6 = 0x7E66000000000009; public mixed $v = null; }
class Q { public int $h = 0x7E66000000000018; public mixed $m = 1; public int $k = 2; }
function addi(int &$x, int $y): int { $x += $y; $x++; return $x; }
function putm(mixed &$x, mixed $y): void { $x = $y; }
function app(string &$s): void { $s .= 'z'; }
function push(array &$a): void { $a[] = 9; $a['w'][] = 8; }
function bind(Q $q): int { $r = &$q->k; $r++; $m = &$q->m; $m = [$m]; $m[] = 4; return $r; }
$q = new Q; echo bind($q), json_encode($q), "\n";
$p = new P;
$p->m = [1]; $p->m[] = 2; $p->m['x']['y'] = 3; $p->v[] = 1; $p->v['k'][] = 2; $p->q[] = 5; $p->a[1][] = 7; $p->a[3]['z'] = 1;
putm($p->m, $p->m); addi($p->n, 4); app($p->s); push($p->a); array_push($p->a, 1); sort($p->v['k']);
foreach ($p->a as &$e) { if (is_int($e)) { $e *= 2; } } unset($e);
echo json_encode($p), "\n";
$k = 0x7E66000000000018;
$m = [$k => [1, 'a'], 'p' => $k, 'q' => [2]];
$m[$k][] = 'b'; $m[$k]['n']['o'] = 1; $m['q'][] = 3; putm($m['q'], [$m['q']]); $m['q'][0][] = 4;
foreach ($m as $i => &$w) { if (is_array($w)) { $w[] = $i; $w['t'][] = 0; } } unset($w);
echo json_encode($m), "\n";
$l = [$k => [[1]], 2 => [[2]]]; push($l[$k]); push($l[2]); $l[$k][0][] = 5;
$i = [$k => 1, 0x7E66000000000058 => 2]; addi($i[$k], 1); addi($i[0x7E66000000000058], 1); foreach ($i as &$j) { addi($j, 1); } unset($j);
echo json_encode([$l, $i]), "\n";
$name = 'm'; putm($p->$name, 5); $o = new stdClass; $o->a = $k; $o->b = [1]; $o->b[] = 2; putm($o->b, 6); $o->c['d'][] = 1;
echo json_encode([$p->m, $o, isset($p->v['k'], $p->q)]), "\n";
$u = unserialize(serialize($q)); $u->m[] = 1; echo json_encode($u), "\n";
