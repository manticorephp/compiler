<?php
// A closure called with too few arguments runs instead of throwing ArgumentCountError
// issue: #1016
function g($a, $b) { echo "$a$b\n"; }
$c = function ($a, $b) { g($a, $b); };
try { $c(1); } catch (ArgumentCountError $e) { echo get_class($e), "\n"; }
