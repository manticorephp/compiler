<?php
// call_user_func_array with a runtime-built array reports a positional entry after a named one as "during unpacking".
// issue: #778
function f($a, $b = 2) { return "$a-$b"; }
function build(int $n): array { $r = ['b' => 1]; for ($i = 0; $i < $n; $i++) { $r[] = $i; } return $r; }
try { echo call_user_func_array('f', build(1)), "\n"; } catch (\Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
