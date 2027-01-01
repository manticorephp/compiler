<?php
// A `yield` in a key of a nested array write, at any level: the keys are evaluated before the walk opens, in php's order.
class T { public mixed $m = ['a' => ['b' => 1]]; public array $xs = ['a' => ['b' => 1], 'z' => 's']; public static mixed $s = ['a' => ['b' => 1]]; }
function t($x) { echo 't', json_encode($x), "\n"; return $x; }
function putm(mixed &$x, $y) { $x = $y; }
function burn($n) { $a = [1, 2, 3, $n]; return $n ? burn($n - 1) + count($a) : 0; }
function order($m) { $m[yield t(1)][t('k')][yield t(2)] = yield t(3); putm($m[yield t(4)]['b'], yield t(5)); $r = [&$m['x'][yield t(6)]]; $r[0] = 0; unset($r); yield $m; }
function local($m) { $q = &$m; $m[yield 1]['b'] = 2; $m[yield 1][] = 3; $m['a'][yield 1]['x'][yield 2]['y'] = [yield 3]; $m[yield 1]['n'] ??= 4; unset($m[yield 1]['b']); yield $q; }
function prop($m) { $o = new T; $o->m[yield 1]['b'] = $m; $o->xs[yield 1]['c'] = 3; T::$s[yield 1]['d'] = 4; $r = &$o->m[yield 1]['r']; $r = 5; unset($r); yield [$o, T::$s]; }
function &byRef(array &$m) { yield $m[yield 1]['b']; yield $m['a'][yield 2]; }
foreach (['order', 'local', 'prop'] as $f) {
    foreach ([[], ['a' => ['b' => [1]], 'z' => 's']] as $m) {
        $g = $f($m);
        $g->current();
        while ($g->valid()) { burn(50); $r = $g->send('a'); if (is_array($r)) { echo $f, json_encode($r), "\n"; } }
        $g = $f($m);
        $g->current();
        burn(50);
        $g = null;
        $g = $f($m);
        $g->current();
        burn(50);
        try { $g->throw(new Exception('x')); } catch (Exception $e) { echo $e->getMessage(), "\n"; }
    }
}
$m = ['a' => ['b' => 1, 'c' => 's']];
$g = byRef($m);
$g->current();
var_dump($g->send('a'));
$g->next();
var_dump($g->send('c'));
