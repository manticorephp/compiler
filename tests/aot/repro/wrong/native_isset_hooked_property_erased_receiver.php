<?php
// native: isset() of a property with a get hook through an erased receiver answers false (php runs the hook: true).
// issue: #884
// @native
class H { public string $a { get => 'x'; } }
class P { public $a = 'p'; }
function f(mixed $o): string { return isset($o->a) ? 'set' : 'unset'; }
echo f(new H), "\n", f(new P), "\n";
