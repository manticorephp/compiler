<?php
// echo of a null ReflectionNamedType (getReturnType() of a method with none) segfaults
// issue: #1091
class C { public function f() {} }
echo (new ReflectionMethod(C::class, 'f'))->getReturnType(), "|\n";
