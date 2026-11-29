<?php
// A by-reference foreach over a `mixed` value holding an object raises an Error (was SIGSEGV) instead of walking its properties by reference.
// issue: #838
class P { public $a = 1; public $b = 2; }
function walk(mixed $v): mixed { foreach ($v as $k => &$x) { $x = $k; } return $v; }
var_dump(walk(new P));
