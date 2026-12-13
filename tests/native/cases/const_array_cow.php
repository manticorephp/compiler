<?php
// Constant array literals are static data: every write to a copy must leave the literal as written.
function ints(): array { return [10, 30, 20]; }
function map(): array { return ['a' => 1, 'b' => 2, 'c' => 3]; }
function sparse(): array { return [5 => 'five', 2 => 'two', -3 => 'neg']; }
function strs(): array { return ['pear', 'apple', 'fig']; }
function floats(): array { return [1.5, -2.25, 0.0]; }
function bools(): array { return [true, false, true]; }
function nested(): array { return ['x' => [1, 2], 'y' => [], 'z' => [3]]; }
function deep(): array { return [[['k' => 'v']]]; }
function scalars(): array { return [1, null, 2.5, true, -7, 0.0]; }
function mixedKeys(): array { return [7 => 1, 'k' => 2, 0 => 3]; }

function mutate(): void
{
    $a = ints(); $a[] = 40; $a[0] = 11; echo implode(',', $a), "\n";
    $a = ints(); sort($a); echo implode(',', $a), "\n";
    $a = ints(); echo array_pop($a), ' ', array_shift($a), ' ', implode(',', $a), "\n";
    $a = ints(); array_unshift($a, 9); echo implode(',', $a), "\n";
    $a = ints(); foreach ($a as &$v) { $v *= 2; } unset($v); echo implode(',', $a), "\n";
    $a = ints(); $r = &$a[1]; $r = 99; unset($r); echo implode(',', $a), "\n";
    $a = ints(); unset($a[1]); $a[] = 1; echo json_encode($a), "\n";
    $a = ints(); echo next($a), current($a), "\n";
    $a = ints(); echo current($a), "\n";
    $m = map(); $m['a'] += 100; $m['d'] = 4; unset($m['b']); echo json_encode($m), "\n";
    $m = map(); $m[] = 7; echo json_encode($m), "\n";
    $m = map(); ksort($m); arsort($m); echo json_encode($m), "\n";
    $s = sparse(); $s[] = 'next'; echo json_encode($s), "\n";
    $t = strs(); sort($t); $t[0] .= '!'; echo implode(' ', $t), "\n";
    $f = floats(); $f[0] += 1; echo implode(' ', $f), ' ', array_sum($f), "\n";
    $b = bools(); $b[1] = true; echo json_encode($b), "\n";
    $n = nested(); $n['x'][] = 5; $n['y'][] = 6; $n['z'][0] = 30; echo json_encode($n), "\n";
    $d = deep(); $d[0][0]['k'] = 'w'; $d[0][] = []; echo json_encode($d), "\n";
    $c = scalars(); $c[1] = 'now'; $c[] = 3; echo json_encode($c), "\n";
    $k = mixedKeys(); $k[] = 4; echo json_encode($k), "\n";
    echo json_encode([ints(), map(), sparse(), strs()]), "\n";
    echo json_encode([floats(), bools(), nested(), deep(), mixedKeys()]), "\n";
    var_dump(scalars());
}

function gen(): \Generator
{
    for ($i = 0; $i < 3; $i++) {
        $a = [1, 2, 3];
        $a[$i] = 0;
        yield implode('', $a);
    }
}

for ($i = 0; $i < 3; $i++) {
    mutate();
}
foreach (gen() as $line) {
    echo $line, "\n";
}
$fiber = new \Fiber(function (): void {
    $m = map();
    $m['a'] = 5;
    \Fiber::suspend();
    echo json_encode([$m, map()]), "\n";
});
$fiber->start();
$x = map();
$x['c'] = 0;
echo json_encode($x), "\n";
$fiber->resume();
gc_collect_cycles();
$hit = 0;
for ($i = 0; $i < 100000; $i++) {
    $m = map();
    $m['a'] = $i;
    $hit += map()['a'] + (ints())[2];
}
echo $hit, "\n";
