<?php
// unserialize() raises TypeError for a value of the wrong type in an enum- or class-typed property (?E, ?B).
enum E: string { case A = 'a'; }
class B {}
class C { public ?E $e = null; public ?B $b = null; }
$cases = [
    'O:1:"C":1:{s:1:"e";i:5;}',
    'O:1:"C":1:{s:1:"e";s:1:"a";}',
    'O:1:"C":1:{s:1:"b";O:8:"stdClass":0:{}}',
    'O:1:"C":2:{s:1:"e";E:3:"E:A";s:1:"b";O:1:"B":0:{}}',
];
foreach ($cases as $s) {
    try {
        $o = unserialize($s);
        echo $o->e === E::A ? "A" : "-", ' ', $o->b instanceof B ? "B" : "-", "\n";
    } catch (\TypeError $e) {
        echo $e->getMessage(), "\n";
    }
}
