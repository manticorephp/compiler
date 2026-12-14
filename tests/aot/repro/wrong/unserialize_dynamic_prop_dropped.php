<?php
// unserialize() drops a property the class does not declare, where php creates it as a dynamic property.
// issue: #931
class P { public int $x = 0; }
$o = unserialize('O:1:"P":2:{s:1:"x";i:1;s:3:"dyn";i:7;}');
var_dump(get_object_vars($o));
