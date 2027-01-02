<?php
// A top-level class extending a parent declared under a runtime if fails to compile: "class P is not declared".
// issue: #1157
$c = count($argv) > 0;
if ($c) { class P { function f() { echo "P\n"; } } }
class Q extends P {}
(new Q)->f();
