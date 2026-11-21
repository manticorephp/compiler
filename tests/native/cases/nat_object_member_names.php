<?php
// property_exists / get_class_methods / get_parent_class over runtime names, get_object_vars inside a class closure.
class P { private $pp = 1; protected $pr = 2; public static $ps; public function pm() {} private function hidden() {} }
#[\AllowDynamicProperties]
class C extends P { public $c = 3; public function cm() {} }
function dyn(string $s): string { return $s; }
$o = new C;
$o->dyn = 4;
foreach (['pp', 'pr', 'ps', 'c', 'dyn', 'nope'] as $p) {
    echo $p, ': ', var_export(property_exists(dyn('C'), $p), true), ' ', var_export(property_exists($o, $p), true), "\n";
}
var_dump(property_exists('Nope', 'x'), property_exists(C::class, 'c'));
var_dump(get_class_methods(dyn('C')));
var_dump(get_parent_class(dyn('C')), get_parent_class($o), get_parent_class(new P));
