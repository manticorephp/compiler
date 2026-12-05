<?php
// print_r / var_export with a `$return` known only at run time.
$t = $argc > 0;
$f = !$t;
$s = print_r([1, 'a' => 2], $t);
echo "len=", strlen($s), "\n";
$r = print_r("x\n", $f);
var_dump($r);
$e = var_export(['k' => true], $t);
echo $e, "\n";
var_dump(var_export(1.5, $f));
