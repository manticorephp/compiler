<?php
// A nested element write into an uninitialized typed array property throws instead of creating the array.
// issue: #1169
class A { public array $m; }
$x = new A; $x->m["k"]["l"] = 1; echo count($x->m), "\n";
