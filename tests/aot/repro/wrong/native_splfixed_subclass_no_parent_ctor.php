<?php
// Native: an SplFixedArray subclass whose constructor skips the parent's raises "Undefined array key 0" on count()
// issue: #797
// @native
class NoParentCtor extends SplFixedArray { public function __construct() {} }
$n = new NoParentCtor();
echo count($n), "\n";
try { $n[0] = 1; } catch (\Throwable $ex) { echo get_class($ex), ": ", $ex->getMessage(), "\n"; }
