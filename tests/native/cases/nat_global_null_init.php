<?php
// A global the main scope only initialises to null, an object everywhere else.
$name = "hello";
class Box { public int $v = 0; }
$obj = null;
function mkObj() { global $obj; $obj = new Box(); $obj->v = 42; }
function readObj() { global $obj; return $obj->v; }
function greet() { global $name; return $name . "!"; }
mkObj();
echo greet(), ' ', readObj(), "\n";
