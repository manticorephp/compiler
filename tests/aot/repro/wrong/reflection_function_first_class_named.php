<?php
// ReflectionFunction of a first-class callable made from a named function throws "Closure is not reflectable" instead of naming the function.
// issue: #847
function named() {}
$s = "named";
echo (new ReflectionFunction(strlen(...)))->getName(), "\n";
echo (new ReflectionFunction($s(...)))->getName(), "\n";
echo (new ReflectionFunction(Closure::fromCallable("named")))->getName(), "\n";
