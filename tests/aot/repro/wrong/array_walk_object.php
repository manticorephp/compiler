<?php
// array_walk() on an object throws TypeError instead of walking its properties
// issue: #997
$o = new stdClass;
$o->a = 1;
array_walk($o, function (&$v, $k) { echo "$k=$v\n"; $v = 2; });
var_dump($o->a);
