<?php
// unset($c[a][b]) through cell levels creates no missing outer level; a scalar outer level raises php's Error.
class H { public $p; }
function mk(): mixed { return ['a' => ['b' => 1, 'c' => 2], 'n' => null, 's' => 5, 't' => 'str', 'f' => false, 'o' => new H]; }
$c = mk();
unset($c['a']['b']);
var_dump($c['a']);
unset($c['x']['y']);
unset($c['n']['y']);
foreach (['s', 't', 'f', 'o'] as $w) {
    try { unset($c[$w]['y']); echo "no error\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
var_dump(array_keys($c));
$k = 'a';
unset($c[$k]['c']);
var_dump($c['a']);
$d = mk();
$e = $d;
unset($e['a']['c']);
var_dump(count($d['a']), count($e['a']));

$h = new H;
$h->p = mk();
unset($h->p['a']['b']);
unset($h->p['q']['r']);
var_dump(array_keys($h->p), $h->p['a']);
$g = mk(); $g['l1'] = ['l2' => ['l3' => 1, 'z' => 2]];
unset($g['l1']['l2']['l3']);
unset($g['l1']['zz']['l3']);
var_dump($g['l1']);
