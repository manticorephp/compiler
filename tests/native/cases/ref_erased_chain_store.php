<?php
class St {
    /** @var array<string, int[]> */
    public array $h = [];
    /** @var array<string, int[]> */
    public array $vars = ['k' => [1, 2, 3]];
    public array $bare = [];
}
class Res { public $multi; function __construct() { $this->multi = new St; } }
function f(Res $r, $id) {
    $r->multi->h[$id][] = 7;
    $r->multi->h['z'] = [1];
    unset($r->multi->h['z']);
    $r->multi->h[$id][$id] = 3;
    $r->multi->h[$id][0] += 3;
    $r->multi->h[$id][0]++;
    unset($r->multi->h[$id][1]);
    array_splice($r->multi->vars['k'], 1, 1);
    $r->multi->vars['k'][] = 9;
    $r->multi->bare[$id][] = null;
    $r->multi->bare[$id][] = 7;
}
$r = new Res;
f($r, 'a');
f($r, 'b');
var_dump($r->multi->h, $r->multi->vars, $r->multi->bare);
