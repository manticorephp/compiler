<?php
// ReflectionProperty::isInitialized() is true for a typed static property that was never written
class T { public static int $u; }
var_dump((new ReflectionProperty('T', 'u'))->isInitialized());
var_dump((new ReflectionProperty('T', 'u'))->isReadable(null));
