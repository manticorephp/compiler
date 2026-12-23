<?php
// A closure created in a static method that uses $this and is bound later with Closure::bind fatals on the native backend.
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
// never bound: still an Error
try { $g = Maker::make(); $g('v', 6); } catch (Error $e) { echo get_class($e), "\n"; }
// a nested closure takes the bound one's $this
class Nest {
    public static function make(): Closure {
        return function () { return (fn() => $this->v)(); };
    }
}
echo Closure::bind(Nest::make(), $o, Box::class)(), "\n";
