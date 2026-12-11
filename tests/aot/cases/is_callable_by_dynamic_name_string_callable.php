<?php
// is_callable called through a string name answers false for a callable string ("strlen").
$f = "is_callable";
var_dump($f("strlen"));
