<?php
// a bare `return;` in a function that returns a value elsewhere is null, whatever the value's kind (cell, string, object)
class G {
    public function a($x) { if ($x) { return; } return 'sel'; }
    public function o($x) { if ($x) { return; } return new G; }
}
function f($x) { if ($x) { return; } return 'sel'; }
function s($x) { if ($x) { return; } return 'sel' . $x; }
$g = new G;
$m = 'a';
var_dump($g->a(true), f(true), $g->$m(true), call_user_func([$g, 'a'], true), s(true), $g->o(true));
var_dump($g->a(false), f(false), s(1), $g->o(false) instanceof G);
echo implode(' ', array_filter(['x' => 'select', 'y' => $g->a(true), 'z' => 'from'], fn ($v) => (string) $v !== '')), "\n";
