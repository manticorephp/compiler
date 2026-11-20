<?php
// json_encode of an array holding a reference to itself reports recursion (6), like php
$a = [1];
$a[] = &$a;
var_dump(json_encode($a), json_last_error(), json_last_error_msg());
$b = ['x' => 1];
$b['self'] = &$b;
var_dump(json_encode($b, JSON_PARTIAL_OUTPUT_ON_ERROR), json_last_error());
$c = [1, 2];
$d = [&$c, &$c, [$c, $c]];
var_dump(json_encode($d), json_last_error());
$e = [1];
$e[] = $e;
var_dump(json_encode($e));
