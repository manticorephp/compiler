<?php
// call_user_func_array with a positional entry after a named one: php's own Error, not the unpacking one
function f($a, $b = 2) { return "$a-$b"; }
try { echo call_user_func_array('f', ['b' => 1, 5]), "\n"; } catch (\Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { echo f(...['b' => 1, 5]), "\n"; } catch (\Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo call_user_func_array('f', ['a' => 3, 'b' => 4]), "\n";
