<?php
// Passing a referenced typed property of a mixed receiver by reference raises "Cannot pass property by reference"
// issue: #1184
class Q { public string $s = "x"; }
function f(string &$x): void { $x = "y"; }
function e(mixed $q): void { f($q->s); echo $q->s, "\n"; }
$q = new Q; $r = &$q->s; unset($r); e($q);
