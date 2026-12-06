<?php
class R { function m($a) { return func_get_args(); } }
var_dump((new ReflectionMethod('R', 'm'))->invoke(new R, 1, 2, 3));
function ff($a) { return func_get_args(); }
var_dump((new ReflectionFunction('ff'))->invoke(1, 2));
