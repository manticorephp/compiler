<?php
// unserialize() stores a typed property strictly ("5" into int, 1 into string, "7" into ?int raise TypeError); only int widens to float.
class A { public int $i = 0; public ?int $n = null; public string $s = ''; public float $f = 0.0; public bool $b = false; }
$cases = [
    'O:1:"A":1:{s:1:"i";s:1:"5";}',
    'O:1:"A":1:{s:1:"i";d:5;}',
    'O:1:"A":1:{s:1:"i";b:1;}',
    'O:1:"A":1:{s:1:"i";d:5.5;}',
    'O:1:"A":1:{s:1:"i";N;}',
    'O:1:"A":1:{s:1:"n";s:1:"7";}',
    'O:1:"A":1:{s:1:"s";i:1;}',
    'O:1:"A":1:{s:1:"f";s:3:"3.5";}',
    'O:1:"A":1:{s:1:"b";i:1;}',
];
foreach ($cases as $c) {
    try {
        $o = unserialize($c);
        echo "stored\n";
    } catch (\TypeError $e) {
        echo $e->getMessage(), "\n";
    }
}
$o = unserialize('O:1:"A":3:{s:1:"f";i:3;s:1:"n";i:7;s:1:"b";b:1;}');
var_dump($o->f, $o->n, $o->b);
// a name another class types is not checked on a class that does not declare it
#[\AllowDynamicProperties]
class D {}
$o = unserialize('O:1:"D":2:{s:1:"i";s:1:"x";s:1:"f";i:2;}');
var_dump($o->i, $o->f);
