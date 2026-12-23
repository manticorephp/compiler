<?php
// Passing a property of a call result or of a constant object by reference loses the write or segfaults
// issue: #984
class O { public int $n = 1; }
const C = new O;
function get(): O { static $o; return $o ??= new O; }
function bump(int &$x) { $x += 10; }
bump(C->n); echo C->n, "\n";
bump(get()->n); echo get()->n, "\n";
