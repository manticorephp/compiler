<?php
// A closure created in a static method that uses $this and is bound later with Closure::bind fatals on the native backend.
// issue: #902
class Box { public $v = 0; }
class Maker {
    public static function make(): Closure {
        return function ($k, $x) { $this->$k = $x; };
    }
}
$o = new Box;
$f = Closure::bind(Maker::make(), $o, Box::class);
$f('v', 5);
echo $o->v, "\n";
