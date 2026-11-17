<?php
// Arithmetic on a leading-numeric string ("5 apples") returns a number instead of throwing TypeError (where php warns, we throw).
// issue: #725
function add(mixed $s): mixed { return $s + 1; }
try { var_dump(add("5 apples")); } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { var_dump(add("apples")); } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
var_dump(add("5"));
var_dump(add(" 5"));
