<?php
// @nbe-rounds
class P { public function __construct(public int $x = 0) { echo "ctor ", basename("/a/b/c.php"), " $x\n"; } }
$c = 'P';
$o = new $c(2);
call_user_func_array([$o, '__construct'], [5]);
var_dump($o->x);
