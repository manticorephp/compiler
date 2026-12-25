<?php
// An exception cast to string, printed or dumped shows no stack frames when the program calls no trace query itself.
// issue: #1077
function make(): Exception { return new Exception('x'); }
$e = make();
echo str_contains((string)$e, 'make()') ? 'frames' : 'no frames', "\n";
echo str_contains(print_r($e, true), '[function] => make') ? 'frames' : 'no frames', "\n";
ob_start();
var_dump($e);
echo str_contains((string)ob_get_clean(), '"make"') ? 'frames' : 'no frames', "\n";
