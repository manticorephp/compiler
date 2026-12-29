<?php
// echo of a null ReflectionNamedType (getReturnType() of a method with none) segfaults
class C { public function f() {} }
echo (new ReflectionMethod(C::class, 'f'))->getReturnType(), "|\n";
