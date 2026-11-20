<?php
// function_exists of a runtime name: builtins, stdlib, user functions (case-insensitive, leading `\`), misses
function localHelper(): int { return 1; }
$names = ['strlen', 'STRLEN', '\\strlen', 'array_map', 'json_decode', 'str_contains', 'localHelper', 'LOCALHELPER',
    '\\localHelper', 'no_such_function_zzz', '', 'aaa', 'zzzz'];
foreach ($names as $n) {
    echo $n, '=', function_exists($n) ? 'y' : 'n', "\n";
}
$p = 'strlen';
var_dump(function_exists('strlen') === function_exists($p));
