<?php
// spreading into a variadic through a callable named at run time prints nothing or segfaults (LLVM)
// issue: #1125
class O { static function s(string $m, string ...$r) { return $m . implode('', $r); } }
function g(string $m, string ...$r) { return $m . implode('', $r); }
$s = implode('', ['s']);
$g = implode('', ['g']);
echo [O::class, $s]('c', ...['x']), "\n";
echo $g('c', ...['y']), "\n";
