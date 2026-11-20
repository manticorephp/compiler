<?php
// get_object_vars from a sibling class shows the protected members declared by a common ancestor
class Base { protected $p = 1; public $u = 0; private $hid = 9; }
class A extends Base {
    protected $q = 2;
    public function dump(object $o): array { return get_object_vars($o); }
}
class B extends Base { protected $r = 3; }
class C extends Base { protected $p = 5; protected $s = 4; }
class D extends B { protected $t = 6; }
class Lone { protected $z = 7; public $w = 8; }
$a = new A();
var_dump($a->dump(new B()), $a->dump(new C()), $a->dump(new D()), $a->dump(new Lone()), $a->dump(new A()));
