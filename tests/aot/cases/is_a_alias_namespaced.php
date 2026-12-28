<?php
// class_alias() of a namespaced class: the runtime name resolves to the class behind it.

namespace App\Model {
    interface Shape {}
    class Base implements Shape {}
    class Cube extends Base {}
}

namespace {
    function pick(array $names, int $i): string { return $names[$i]; }

    class_alias('App\\Model\\Cube', 'Legacy\\Cube');
    class_alias('App\\Model\\Base', 'OldBase');
    $subjects = ['App\\Model\\Cube', '\\App\\Model\\Cube', 'Legacy\\Cube', '\\legacy\\cube', 'Cube'];
    $targets = ['App\\Model\\Shape', '\\App\\Model\\Base', 'OldBase', 'Legacy\\Cube'];
    $cube = new \App\Model\Cube();
    for ($i = 0; $i < 5; $i++) {
        $name = pick($subjects, $i);
        echo $name, ': ', is_a($name, \App\Model\Base::class, true) ? '1' : '0', is_subclass_of($name, 'App\\Model\\Cube') ? '1' : '0';
        for ($j = 0; $j < 4; $j++) {
            $class = pick($targets, $j);
            echo ' ', is_a($name, $class, true) ? '1' : '0', is_subclass_of($name, $class) ? '1' : '0';
        }
        echo "\n";
    }
    for ($j = 0; $j < 4; $j++) {
        $class = pick($targets, $j);
        echo $cube instanceof $class ? '1' : '0', is_subclass_of($cube, $class) ? '1' : '0', ' ';
    }
    echo "\n";
}
