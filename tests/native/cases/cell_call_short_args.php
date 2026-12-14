<?php
// a call passing fewer arguments than ANOTHER class's method requires shares the helper; the ArgumentCountError still names its own site
class A { public function nx() { return 'A'; } }
class B { public function nx($x) { return "B$x"; } }
interface It {}
function call1($o) { return $o->nx(); }
function call2($o) {
    return $o->nx();
}
echo call1(new A), call2(new A), "\n";
foreach (['call1', 'call2'] as $f) {
    try { echo $f(new B); } catch (ArgumentCountError $e) { echo str_replace(__FILE__, 'F', $e->getMessage()), "\n"; }
}
