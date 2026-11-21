<?php
// A list of arrays spread into a variadic: the pack holds array words, whatever the keys of the spread array.
function m2(array ...$arrays): int { $n = 0; foreach ($arrays as $a) { $n += count($a); } return $n; }
$y = [[1], [2, 3]];
echo m2(...$y), ' ', m2(...[4 => [1], 9 => [1, 2, 3]]), "\n";
echo json_encode(array_merge(...[3 => [1], 7 => [2]])), ' ', json_encode(array_merge([0], ...$y)), "\n";
