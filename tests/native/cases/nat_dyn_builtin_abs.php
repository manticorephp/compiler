<?php
// abs and sizeof called by a name built at run time: the int / float nature of the argument is kept
function pick(int $i): string { return ['a' . 'bs', 'size' . 'of'][$i]; }
$f = pick(0);
var_dump($f(-5), $f(2.5), $f(-0.25), $f(7));
$g = pick(1);
var_dump($g([1, 2, 3]));
