<?php
// echo of ReflectionParameter::getType() on an untyped parameter segfaults
// issue: #1023
function i($x) {}
foreach ((new ReflectionFunction("i"))->getParameters() as $p) { echo $p->getType(), "|"; }
echo "ok\n";
