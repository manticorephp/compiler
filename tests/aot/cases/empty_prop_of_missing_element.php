<?php
// empty() over a property behind a missing array element is true, never an Error
class M { public $enumType = null; public $x = 'a'; public $flag = 1; }
class C { /** @var array<string, M> */ public array $fm = []; }
$c = new C;
$c->fm['a'] = new M;
foreach (['a', 'zz'] as $k) {
    var_dump(empty($c->fm[$k]->enumType), empty($c->fm[$k]->x), empty($c->fm[$k]->flag), isset($c->fm[$k]->x), $c->fm[$k]->x ?? 'd');
}
