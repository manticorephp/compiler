<?php
// Functions named by a string callable keep an erased array param; one never named dynamically is still narrowed.
function dyn_first(array $array): mixed { foreach ($array as $v) { return $v; } return null; }
function dyn_last(array $array): mixed { $r = null; foreach ($array as $v) { $r = $v; } return $r; }
function static_only(array $array): int { $n = 0; foreach ($array as $v) { $n += $v[0]; } return $n; }
class K { public static function first(array $a): mixed { foreach ($a as $v) { return $v; } return null; } }
function via(string $f, array $args): mixed { return $f(...$args); }
echo json_encode(dyn_first([[1, 2], [3]])), "\n";
echo json_encode(dyn_last([[1, 2], [3]])), "\n";
echo static_only([[4], [5]]), "\n";
echo json_encode(K::first([[7], [8]])), "\n";
echo json_encode(via('dyn_first', [['h' => 'a']])), "\n";
echo json_encode(via('DYN_LAST', [['x' => 'p', 'y' => 'q']])), "\n";
echo json_encode(call_user_func('dyn_first', ['k' => 'v'])), "\n";
echo json_encode(call_user_func_array('dyn_last', [['k' => 1.5, 'j' => 2.5]])), "\n";
echo json_encode(array_map('dyn_first', [['a' => 'z'], ['b' => 'w']])), "\n";
$f = dyn_first(...);
echo json_encode($f(['fcc' => true])), "\n";
echo json_encode(call_user_func(['K', 'first'], ['q' => 'arr'])), "\n";
echo json_encode(call_user_func('K::first', ['q' => 'str'])), "\n";
$name = 'dyn_' . 'first';
echo json_encode(via($name, [['n' => 'built']])), "\n";
function only_once(array $array): mixed { foreach ($array as $v) { return $v; } return null; }
echo json_encode(only_once([[9], [8]])), "\n";
echo json_encode(via('only_once', [['h' => 'lit']])), "\n";
