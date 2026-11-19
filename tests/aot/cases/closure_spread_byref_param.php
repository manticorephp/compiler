<?php
// A spread of references into a known closure's by-ref params (`array &$l`
// and untyped `&$l`): each param binds the element's reference box. The
// arguments went in as values and the callee dereferenced them (SIGSEGV).
$push = function (array &$l, int $v): void { $l[] = $v; };
$xs = [1];
$args = [&$xs, 5];
$push(...$args);
$push(...$args);
var_dump($xs);
$set = function (&$l, $v = 'd'): void { $l = $v; };
$s = 'a';
$sargs = [&$s];
$set(...$sargs);
var_dump($s);
$sargs2 = [&$s, 'e'];
$set(...$sargs2);
var_dump($s);
$ys = [];
$push($ys, 3);
var_dump($ys);
