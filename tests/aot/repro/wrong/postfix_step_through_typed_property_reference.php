<?php
// The value of $n-- / $n++ through a reference to an int property is the raw tagged word on the native backend.
// issue: #1170
// @native
class A { public int $i = 8; }
$x = new A; $n = &$x->i; echo $n--, " ", $n++, " ", --$n, " ", $x->i, "\n";
