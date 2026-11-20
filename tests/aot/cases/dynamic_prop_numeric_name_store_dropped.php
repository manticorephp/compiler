<?php
// a dynamic property stored by a numeric literal name on a plain class ($d->{'3'} = 4) is created: foreach / var_export list it
class D { public $a = 1; }
$d = new D;
$d->{'3'} = 4;
foreach ($d as $k => $v) { var_dump($k, $v); }
var_export($d);
echo "\n";
