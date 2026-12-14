<?php
// A promoted property the unserialize payload leaves out reads as 0 / null instead of php's "must not be accessed before initialization" Error.
// issue: #930
class R { public function __construct(public readonly int $x = 1, public array $a = []) {} }
$o = unserialize('O:1:"R":0:{}');
try { var_dump($o->x); } catch (\Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { var_dump($o->a); } catch (\Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
