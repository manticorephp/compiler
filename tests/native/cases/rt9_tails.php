<?php
// Runtime round 9 tails (stdlib.md §49): json object keys interned across decodes (repeated / numeric / escaped /
// duplicate keys), cell % cell inline (zero divisor, PHP_INT_MIN % -1, non-int operands), a cell receiver borrowed from
// a local array, a raise inside a function inlined into a loop, an
// inline-int cell into an int parameter, property names chosen at run time (same length, same first byte).
function erase(mixed $v): mixed { return $v; }

$doc = '[{"id":1,"name":"a","10":"x","kéy":2},{"id":2,"name":"b","10":"y","kéy":3},{"id":3,"id":4,"name":"c"}]';
for ($r = 0; $r < 3; $r++) {
    $v = json_decode($doc, true);
    echo json_encode($v), "\n";
    $o = json_decode($doc);
    echo $o[2]->id, ' ', $o[0]->{'10'}, ' ', count((array)$o[1]), "\n";
}
var_dump(json_decode('{"":1,"a":{"":2}}', true));

$vals = [erase(17), erase(-17), erase(5), erase('9'), erase(PHP_INT_MIN), erase(-1), erase(0)];
foreach ($vals as $a) {
    foreach ($vals as $b) {
        try {
            echo $a % $b, ' ';
        } catch (DivisionByZeroError $e) {
            echo 'Z ';
        }
    }
    echo "\n";
}

final class Acc
{
    public int $n = 0;
    public function add(int $k): int { $this->n += $k; return $this->n; }
}
$objs = [erase(new Acc()), erase(new Acc())];
$s = 0;
for ($i = 0; $i < 10; $i++) {
    $s += $objs[$i & 1]->add($i);
}
echo $s, "\n";

function tri(int $i, int $j): int { return $i * $j + intdiv($i, $j); }
$t = 0;
for ($i = 1; $i < 6; $i++) {
    for ($j = 3; $j >= -1; $j--) {
        try {
            $t += tri($i, $j);
        } catch (DivisionByZeroError $e) {
            $t += 1000;
        }
    }
}
echo $t, "\n";

function takeInt(int $x): int { return $x * 2; }
foreach ([erase(21), erase('4'), erase(true)] as $c) {
    echo takeInt($c), ' ';
}
try {
    takeInt(erase('x'));
} catch (TypeError $e) {
    echo get_class($e);
}
echo "\n";

final class P
{
    public int $ab = 1;
    public int $ac = 2;
    public int $b = 3;
    public string $abc = 'x';
}
$p = new P();
foreach (['ab', 'ac', 'b', 'abc', erase('a' . 'c')] as $name) {
    echo $p->$name, ' ';
}
echo "\n";

// substr inside a concat: copied from its source (clamped as substr clamps), fresh sources released
$src = 'abcdefghij';
$out = '';
foreach ([[0, 3], [2, -2], [-3, 2], [-20, 4], [8, 10], [11, 1], [10, 0], [3, -20], [-1, -1]] as [$st, $ln]) {
    $out = $out . substr($src, $st, $ln) . '|';
    echo '[' . substr($src, $st, $ln) . ']', substr($src, $st) . '.', "\n";
}
echo $out, ' ', 'x' . substr(str_repeat('ab', 4), 1, 5) . 'y', ' ', substr($src, 4) . substr($src . 'k', -3), "\n";
