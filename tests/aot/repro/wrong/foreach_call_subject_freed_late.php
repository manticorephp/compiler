<?php
// The array a foreach iterates straight from a call is freed at function exit instead of when the loop ends
// issue: #1078
class D { public static int $n = 0; public function __destruct() { D::$n++; } }
function vec(): array { return [new D()]; }
function run(): void { foreach (vec() as $o) {} unset($o); echo D::$n, "\n"; }
run();
