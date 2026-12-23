<?php
// PHP 8.6 partial application of builtins

print_r(array_map(abs(?), [-1, 2, -3]));
print_r(array_map(intval(?, 16), ['ff', '10']));
$p = sprintf('%s-%s', ?, ?); echo $p('a', 'b'), "\n";
$p = printf('%d;', ?); $p(5); echo "\n";
var_dump(?)(1.5);
echo count(?)([1, 2]), "\n";
var_dump(in_array(?, [1, 2], true)(2));
echo strlen(?)('abc'), "\n";
echo max(?, 10)(3), " ", min(1, ?, ...)(0, 2), "\n";
echo implode(',', ?)(['x', 'y']), "\n";
echo gettype(?)(null), " ", is_int(?)(1) ? 'int' : 'no', "\n";
$p = str_pad(?, 5, ...); echo '[', $p('a'), "][", $p('b', '*'), "]\n";
echo "-- rest and names\n";
$p = abs(?, ...); echo $p(-1), "\n";
$p = intval(?, ...); echo $p("12"), " ", $p("ff", 16), "\n";
$p = implode(",", ...); echo $p(["a", "b"]), "\n";
$p = substr("hello", ...); echo $p(1), " ", $p(1, 2), "\n";
$p = sqrt(num: ?); echo $p(4), "\n";
$p = round(precision: 1, num: ?); echo $p(2.25), "\n";
foreach ((new ReflectionFunction(intval(?, ...)))->getParameters() as $x) { echo $x->getType(), ' ', $x->name, ';'; }
echo "\n";
try { $p = intval(?, ?, ?); } catch (ArgumentCountError $e) { echo $e->getMessage(), "\n"; }
