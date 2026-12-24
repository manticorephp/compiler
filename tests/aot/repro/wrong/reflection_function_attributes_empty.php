<?php
// ReflectionFunction::getAttributes() returns nothing for a free function.
// issue: #1079
#[Attribute] class Tag {}
#[Tag] function f() {}
foreach ((new ReflectionFunction('f'))->getAttributes() as $a) { echo $a->getName(), "\n"; }
echo "done\n";
