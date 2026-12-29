<?php
// A property read on an erased receiver is the reader's +1 when some class keeps the name as a typed array; an element
// write / unset through it gives that count back first, and drops the element it overwrites.
class G { /** @var array<string, string> */ public array $s = []; /** @var int[] */ public array $li = [1,2,3]; /** @var array<string, array<string,int>> */ public array $nn = []; public array $un = []; public string $str = 'q'; public ?G $o = null;
 function __construct(int $i) { $this->s = ['a' => "v$i", 'b' => "w$i"]; $this->li[] = $i; $this->nn = ['x' => ['y' => $i, 'z' => 2]]; $this->un = ['k' => "u$i", 'l' => [$i]]; $this->str .= $i; } }
class H { public $s = 5; public $li = null; public $nn = 'z'; public $un; public $str = 7; public $o; }
function any(int $i): mixed { return $i < 0 ? new H : new G($i); }
function c_read($g, $i) { return $g->s['a'] . $g->li[0] . $g->nn['x']['y'] . $g->un['k'] . $g->un['l'][0] . $g->str; }
function c_fe($g, $i) { $t = ''; foreach ($g->s as $k => $v) $t .= "$k$v"; foreach ($g->li as $v) $t .= $v; foreach ($g->nn as $a) foreach ($a as $z) $t .= $z; foreach ($g->un as $q) $t .= is_array($q) ? 'A' : $q; return $t; }
function c_cnt($g, $i) { return count($g->s) . count($g->li) . count($g->nn['x']) . count($g->un); }
function c_loc($g, $i) { $x = $g->s; $y = $g->li; $z = $g->nn; $u = $g->un; $x['q'] = 1; $y[] = 4; $z['x']['y'] = 0; $u[] = 'p'; return json_encode([$x, $y, $z, $u, $g->s, $g->li, $g->nn, $g->un]); }
function c_iss($g, $i) { return (isset($g->s['a']) ? 1 : 0) . (isset($g->nn['x']['q']) ? 1 : 0) . (isset($g->un['l'][0]) ? 1 : 0) . (empty($g->li) ? 1 : 0) . ($g->s ? 1 : 0) . (!$g->un ? 1 : 0) . (isset($g->li) ? 1 : 0); }
function c_coal($g, $i) { return ($g->s['zz'] ?? 'd') . ($g->nn['x']['y'] ?? 'e') . ($g->nn['q']['y'] ?? 'e') . count($g->li ?? []) . count($g->un ?: [1]) . ($g->un['k'] ?? ''); }
function c_wr($g, $i) { $g->s['c'] = "n$i"; $g->s['a'] = "m$i"; $g->li[] = 9; $g->li[0] = 8; $g->nn['x']['y'] = 5; $g->nn['w'] = ['e' => $i]; $g->un['k'] = "g$i"; $g->un['l'][] = 'h'; $g->un[] = [$i]; return json_encode($g); }
function c_uns($g, $i) { unset($g->s['a'], $g->li[1], $g->nn['x']['y'], $g->un['k'], $g->un['l'][0]); unset($g->nn['x']); return json_encode($g); }
function c_cmp($g, $i) { $g->li[0] += 5; $g->s['a'] .= 'x'; $g->nn['x']['y']++; $g->un['l'][0] += 2; $g->un['k'] .= "z"; $g->un['new'] ??= [1]; $g->s['new'] ??= "x$i"; return json_encode($g); }
function sink(array $a) { return count($a); }
function c_arg($g, $i) { return sink($g->s) . sink($g->li) . sink($g->un) . implode(',', array_keys($g->s)) . implode(',', array_map(fn($x) => $x . 'q', $g->li)) . (in_array(2, $g->li, true) ? 1 : 0) . json_encode(array_merge($g->s, $g->un)); }
function c_ret2($g) { return $g->s; } function c_ret3($g): array { return $g->li; }
function c_ret($g, $i) { return count(c_ret2($g)) . count(c_ret3($g)) . count($i ? $g->s : $g->li) . json_encode([$g->s, 'k' => $g->un] + ['z' => $g->li]); }
function c_eq($g, $i) { return ($g->s === ['a' => "v$i", 'b' => "w$i"] ? 1 : 0) . ($g->li == [1,2,3,$i] ? 1 : 0) . ($g->s === null ? 1 : 0) . (is_array($g->un) ? 1 : 0) . gettype($g->nn) . (is_string($g->s) ? 1 : 0); }
function c_ref($g, $i) { $r = &$g->un['l']; $r[] = 3; unset($r); sort($g->li); array_push($g->li, 4); return json_encode($g); }
function c_set($g, $i) { $g->s = ['a' => "q$i"]; $g->li = [$i]; $g->un = $g->s; $g->nn = ['x' => ['y' => $i]]; [$a, $b] = $g->li + [1, 2]; ['a' => $k] = $g->s; return "$a$b$k"; }
function c_str($g, $i) { $g->str = "a$i"; $x = $g->str; $g->str .= 'b'; $g->o = new G($i); $g->o->s['a'] = "zz$i"; return $x . strlen($g->str) . $g->o->s['a'] . $g->o->str . $g->o?->un['k']; }
class S { public array $s = []; }
class SO { public array $so = []; }
function s_str($g, $i) { $g->s['b'] = "s$i"; }
function s_ret($g, $i) { return $g->s['b'] = "s$i"; }
function s_app($g, $i) { $g->s[] = [$i]; $g->s = []; }
function o_set($g, $i) { $g->so['b'] = new \ArrayObject([$i]); }
function o_ret($g, $i) { return $g->so['b'] = new \ArrayObject([$i]); }
function drive(string $f, int $n): mixed {
    $r = null;
    if ($f[0] === 'c') { for ($i = 0; $i < $n; $i++) { $g = any($i); $r = $f($g, $i); $g = null; } return $r; }
    $g = $f[0] === 's' ? new S : new SO;
    if ($f[0] === 'o') { $g->so['b'] = new \ArrayObject([1]); }
    for ($i = 0; $i < $n; $i++) { $f($g, $i); }
    return count($f[0] === 's' ? $g->s : $g->so);
}
foreach (['c_read', 'c_fe', 'c_cnt', 'c_loc', 'c_iss', 'c_coal', 'c_wr', 'c_uns', 'c_cmp', 'c_arg', 'c_ret', 'c_eq', 'c_ref', 'c_set', 'c_str', 's_str', 's_ret', 's_app', 'o_set', 'o_ret'] as $t) {
    $r = drive($t, 300);
    $m = memory_get_peak_usage();
    drive($t, 30000);
    echo $t, ' ', $r, ' ', memory_get_peak_usage() - $m < 1500000 ? 'flat' : 'LEAK ' . (memory_get_peak_usage() - $m), "\n";
}
