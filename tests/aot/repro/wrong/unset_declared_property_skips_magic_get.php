<?php
// Reading an unset() declared property does not call __get, and an untyped one stays "initialized" to reflection
// issue: #1081
class M { public $y = 2; public function __get($n) { return "magic $n"; } }
$o = new M;
unset($o->y);
echo $o->y, "\n";
class N { public $y = 2; }
$o = new N;
unset($o->y);
var_dump((new ReflectionProperty('N', 'y'))->isInitialized($o));
