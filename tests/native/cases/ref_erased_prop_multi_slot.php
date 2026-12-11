<?php
class CV { public function __construct(public string $l) {} }
class GA {
    /** @var CV[] */
    public array $choices = [];
}
class GB {
    /** @var int[] */
    public array $choices = [];
}
class GC {
    public array $choices = [];
}
function add(array &$pv, $v): void { $pv[] = $v; }
function f(array &$views, string $g) {
    add($views[$g]->choices, $views[$g] instanceof GA ? new CV($g) : 5);
}
$v = ['a' => new GA, 'b' => new GB, 'c' => new GC];
f($v, 'a'); f($v, 'b'); f($v, 'c'); f($v, 'a');
var_dump($v);
