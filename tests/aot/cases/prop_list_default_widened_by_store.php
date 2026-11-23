<?php
// A bare `array` property whose element type was guessed from a list default (`['a']`) widens to cells when code
// stores another kind into it (through a named local and through a fresh call result); it was read as strings.
final class O { public array $arr = ['a']; public array $n = [1, 2]; }
function mk(): O { return new O(); }
$o = mk();
$o->arr[] = 5;
$o->n[] = 'x';
var_dump($o->arr, $o->n);
echo (string)(mk()->arr[] = 7), "\n";
