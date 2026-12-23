<?php
// ReflectionParameter::getDefaultValue() throws "Undefined constant" for a class constant default
// issue: #1018
class A { const SEP = "+"; }
function g($sep = A::SEP) {}
echo (new ReflectionFunction("g"))->getParameters()[0]->getDefaultValue(), "\n";
