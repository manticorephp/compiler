<?php
final class R { public bool $handlesActivity = true; public array $log = []; public $u = 1; }
function flip(bool &$b): void { $b = !$b; }
function push(array &$a): void { $a[] = 'x'; }
function inc(&$v): void { $v++; }
function run(array $rs, string $id): bool { flip($rs[$id]->handlesActivity); return $rs[$id]->handlesActivity; }
var_dump(run(['a' => new R()], 'a'));
$rs = ['a' => new R(), 'b' => new R()];
push($rs['b']->log);
inc($rs['a']->u);
inc($rs['a']->u);
var_dump($rs['b']->log, $rs['a']->u, $rs['a']->log);
