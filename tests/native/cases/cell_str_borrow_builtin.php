<?php
// string readers over a cell argument: a string cell is read by borrow, any other cell goes through the coercion
function vals(): array { return ['Content-Type', 'a/b/c', 123, 4.5, true, ['a'], 'x']; }
$v = vals();
foreach ($v as $k => $c) {
    echo $k, ': ';
    try {
        echo var_export(strrpos($c, '/'), true), ' ', var_export(str_starts_with($c, '1'), true), ' ', strcmp($c, 'a/b/c'), ' ',
            var_export(strpos($c, 'e'), true), ' ', strlen($c), ' ', substr($c, 1, 2), ' ', var_export(str_contains($c, 'T'), true), ' ', strcspn($c, '/'), "\n";
    } catch (\TypeError $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
$m = ['k' => 'Key', 'n' => 7];
$key = $m['k'];
$i = 0;
while ($i < 3) { echo strtolower($m['k']), strrpos($key, 'e'), str_ends_with($key, 'y') ? 'Y' : 'n', "\n"; $i++; }
// the cell outlives the call: the string is intact after many reads
$s = json_decode('"' . str_repeat('ab', 40) . '"');
for ($j = 0; $j < 5; $j++) { echo strrpos($s, 'ab'), strlen($s), ' '; }
echo "\n", $s === str_repeat('ab', 40) ? 'same' : 'changed', "\n";
