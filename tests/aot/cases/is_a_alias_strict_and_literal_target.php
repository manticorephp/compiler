<?php
// A class_alias() name is the class itself: is_subclass_of() refuses it as its own parent, and a
// literal target sees through an aliased or backslashed subject name.

interface Shape {}
class Base implements Shape {}
class Cube extends Base {}

function subject(int $i): string
{
    return ['Cube', '\\Cube', 'CubeAlias', '\\cubealias', 'Nothing'][$i];
}

function target(int $i): string
{
    return ['Cube', 'CubeAlias', '\\ShapeAlias'][$i];
}

class_alias('Cube', 'CubeAlias');
class_alias('Shape', 'ShapeAlias');

for ($i = 0; $i < 5; $i++) {
    $name = subject($i);
    echo $name, ':';
    echo ' ', is_a($name, 'Cube', true) ? '1' : '0', is_subclass_of($name, 'Cube') ? '1' : '0';
    echo ' ', is_a($name, 'Shape', true) ? '1' : '0', is_subclass_of($name, 'Shape') ? '1' : '0';
    for ($j = 0; $j < 3; $j++) {
        $class = target($j);
        echo ' ', is_a($name, $class, true) ? '1' : '0', is_subclass_of($name, $class) ? '1' : '0';
    }
    echo "\n";
}

$cube = new Cube();
for ($j = 0; $j < 3; $j++) {
    $class = target($j);
    echo $class, ': ', $cube instanceof $class ? '1' : '0', is_subclass_of($cube, $class) ? '1' : '0', "\n";
}
