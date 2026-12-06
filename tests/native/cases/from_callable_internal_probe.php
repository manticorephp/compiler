<?php
final class Box { public int $a = 1; }
function pe(): Closure { static $f; return $f ??= \Closure::fromCallable('property_exists'); }
$f = pe();
var_dump($f(new Box(), 'a'), $f('Box', 'zz'));
try { $f(new Box()); } catch (ArgumentCountError $e) { echo get_class($e), "\n"; }
