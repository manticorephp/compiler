<?php
// Native backend: a builtin called through a run-time name binds a fixed arity and misses sprintf / mixed-case names.
// issue: #780
// @native
$n = [];
foreach (explode(',', 'max,count,sprintf,Substr') as $w) { $n[$w] = $w; }
$f = $n['max']; var_dump($f([4, 9, 2]), $f(1, 5, 3));
$f = $n['count']; var_dump($f([[1, 2], [3]], 1));
$f = $n['sprintf']; var_dump($f('%s-%d', 'a', 2));
$f = $n['Substr']; var_dump($f('hello', 1, 3));
