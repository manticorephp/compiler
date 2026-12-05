<?php
// func_get_args() of a variadic function lists each argument past the fixed ones (not the variadic array as one element)
function v($a, ...$rest) { return func_get_args(); }
class K { public static function s(...$r) { return count(func_get_args()); } public function m(int $x, string ...$t) { return func_get_args(); } }
var_dump(v(1), v(1, 2, 3), K::s(), K::s(4, 5, 6), (new K)->m(7, 'a', 'b'));
