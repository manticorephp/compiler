<?php
// unserialize() creates a property the class does not declare without calling __set, as php does.
#[\AllowDynamicProperties]
class M {
    public int $x = 0;
    public function __set(string $n, mixed $v): void { echo "set $n\n"; }
}
$o = unserialize('O:1:"M":2:{s:1:"x";i:1;s:3:"dyn";i:7;}');
var_dump(get_object_vars($o));
