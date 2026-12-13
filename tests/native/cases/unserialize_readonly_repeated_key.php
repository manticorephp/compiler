<?php
// A readonly property named twice in an unserialize payload keeps the last value, as php does.
class R { public function __construct(public readonly int $x = 1) {} }
$o = unserialize('O:1:"R":2:{s:1:"x";i:5;s:1:"x";i:6;}');
echo $o->x, "\n";
