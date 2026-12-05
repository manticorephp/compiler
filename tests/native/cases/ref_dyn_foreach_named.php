<?php
// A foreach key / value variable, or a local handed to a function named by a string, retyped through a dynamic by-ref call: php retypes the variable.
$fs = [function (&$x) { $x = "s" . $x; }, function (&$x) { $x = $x * 2; }];
function run(array $fs, int $w): void
{
    $f = $fs[$w];
    foreach ([5, 6] as $k => $v) {
        $f($v);
        var_dump($v);
        $f($k);
        var_dump($k);
    }
    foreach (['a' => 1.5] as $k => $v) {
        $f($v);
        var_dump($k, $v);
    }
}
run($fs, 0);
run($fs, 1);
function sfx(&$x) { $x = "n" . $x; }
function dbl(&$x) { $x = $x * 2; }
function run2(string $n): void
{
    $i = 4;
    $n($i);
    var_dump($i);
    foreach ([1, 2] as $v) {
        $n($v);
        var_dump($v);
    }
}
run2('sfx');
run2('dbl');
for ($j = 0; $j < 200000; $j++) {
    $f = $fs[$j % 2];
    foreach ([7] as $v) { $f($v); }
    $s = $j % 2 ? 'sfx' : 'dbl';
    $q = 3;
    $s($q);
}
echo "done\n";
