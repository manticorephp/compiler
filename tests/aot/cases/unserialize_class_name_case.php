<?php
// unserialize() matches class names and allowed_classes case-insensitively.
class Foo { public int $a = 0; }
$o = unserialize('O:8:"stdclass":1:{s:1:"a";i:1;}');
echo get_class($o), "\n";
$o = unserialize('O:3:"foo":1:{s:1:"a";i:2;}');
echo get_class($o), ' ', $o->a, "\n";
$o = unserialize('O:3:"Foo":1:{s:1:"a";i:3;}', ['allowed_classes' => ['FOO']]);
echo get_class($o), "\n";
