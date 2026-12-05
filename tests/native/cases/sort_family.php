<?php
// @nbe-rounds
error_reporting(E_ALL & ~E_DEPRECATED);

function show(string $label, array $a): void { echo $label, ': ', json_encode($a), "\n"; }

$words = ['banana', 'Apple', 'cherry', 'apple', 'Banana', 'date', 'Date', 'APPLE', 'fig', 'banana', '', 'a', 'A', 'b10', 'b9', 'b1'];
foreach ([SORT_REGULAR, SORT_STRING, SORT_STRING | SORT_FLAG_CASE, SORT_NATURAL, SORT_NATURAL | SORT_FLAG_CASE, SORT_LOCALE_STRING] as $fl) {
    $a = $words; sort($a, $fl); show("sort $fl", $a);
    $a = $words; rsort($a, $fl); show("rsort $fl", $a);
}

// SORT_STRING | SORT_FLAG_CASE is stable: equal-folding strings keep their input order (sort and rsort)
$ci = ['b', 'B', 'a', 'A', 'b', 'a', 'B', 'A', 'c', 'C'];
$a = $ci; sort($a, SORT_STRING | SORT_FLAG_CASE); show('ci stable', $a);
$a = $ci; rsort($a, SORT_STRING | SORT_FLAG_CASE); show('ci rstable', $a);

// a long list: many runs, several merge passes; strings with shared prefixes and different lengths
$long = [];
mt_srand(11);
for ($i = 0; $i < 2000; $i++) { $long[] = substr(md5((string)mt_rand()), 0, mt_rand(0, 6)) . ($i % 7 === 0 ? 'Z' : 'z'); }
$s1 = $long; sort($s1, SORT_STRING); echo md5(json_encode($s1)), ' ', $s1[0], ' ', $s1[1999], "\n";
$s2 = $long; rsort($s2, SORT_STRING); echo md5(json_encode($s2)), ' ', $s2[0], ' ', $s2[1999], "\n";
$s3 = $long; sort($s3, SORT_STRING | SORT_FLAG_CASE); echo md5(json_encode($s3)), "\n";
$s4 = $long; usort($s4, 'strcmp'); echo md5(json_encode($s4)), ' ', json_encode($s4 === $s1), "\n";
$s5 = $long; usort($s5, 'strcasecmp'); echo md5(json_encode($s5)), ' ', json_encode($s5 === $s3), "\n";
$s6 = $long; usort($s6, fn($x, $y) => strcmp($x, $y)); echo json_encode($s6 === $s1), "\n";

// ints, floats, numeric strings, mixed: the generic path
$ints = [5, -3, 9, 0, 5, 12, -3, 7];
$a = $ints; sort($a); show('ints', $a);
$a = $ints; rsort($a); show('rints', $a);
$a = $ints; sort($a, SORT_STRING); show('ints as strings', $a);
$a = $ints; sort($a, SORT_NUMERIC); show('ints numeric', $a);
$fl = [1.5, -0.5, 2.25, 1.5, 0.0, 10.0, 9.99];
$a = $fl; sort($a); show('floats', $a);
$a = $fl; rsort($a, SORT_NUMERIC); show('rfloats', $a);
$mixed = [10, '9', 'abc', 2.5, '10', true, null, 'ABC', '1e1', ' 5'];
$a = $mixed; sort($a); var_dump($a === $mixed);
$a = $mixed; sort($a, SORT_STRING); show('mixed string', $a);
$a = $mixed; sort($a, SORT_NUMERIC); show('mixed numeric', $a);
$nums = ['10', '9', '2', '1', '100', '1e1', '0x1', '1.0'];
$a = $nums; sort($a); show('numeric strings', $a);
$a = $nums; sort($a, SORT_STRING); show('numeric strings as strings', $a);

// a sparse / string-keyed array is renumbered
$k = [3 => 'c', 1 => 'a', 'x' => 'b'];
sort($k, SORT_STRING); show('renumbered', $k);
$k = [3 => 'c', 1 => 'a', 'x' => 'b'];
rsort($k, SORT_STRING); show('renumbered r', $k);

// empty, one element
foreach ([[], ['x']] as $e) {
    $a = $e; sort($a, SORT_STRING); show('tiny sort', $a);
    $a = $e; rsort($a, SORT_STRING); show('tiny rsort', $a);
    $a = $e; usort($a, 'strcmp'); show('tiny usort', $a);
    $a = $e; asort($a); ksort($a); arsort($a); krsort($a); uasort($a, fn($x, $y) => 0); uksort($a, fn($x, $y) => 0); show('tiny assoc', $a);
}

// the sort is on a copy: the source is untouched, and a second holder of the buffer stays intact
$src = ['pear', 'apple', 'fig'];
$dst = $src; sort($dst, SORT_STRING);
show('src', $src); show('dst', $dst);

// usort: stable for equal keys
$rows = [];
foreach ([3, 1, 2, 1, 3, 2, 1, 3, 2, 1] as $i => $v) { $rows[] = ['k' => $v, 'id' => $i]; }
usort($rows, fn($x, $y) => $x['k'] <=> $y['k']);
echo implode(' ', array_map(fn($r) => $r['k'] . ':' . $r['id'], $rows)), "\n";
usort($rows, fn($x, $y) => $y['k'] <=> $x['k']);
echo implode(' ', array_map(fn($r) => $r['k'] . ':' . $r['id'], $rows)), "\n";

// callbacks returning bool / float / int
$b = [4, 2, 9, 1, 7, 7, 3];
$a = $b; usort($a, fn($x, $y) => $x > $y); show('bool cb', $a);
$a = $b; usort($a, fn($x, $y) => $x < $y); show('bool cb rev', $a);
$a = $b; usort($a, fn($x, $y) => ($x - $y) * 0.25); show('float cb', $a);
$a = $b; usort($a, fn($x, $y) => ($x - $y) / 10); show('float cb small', $a);
$a = $b; usort($a, fn($x, $y) => ($x - $y) * 100); show('int cb big', $a);
$a = $b; usort($a, function ($x, $y) { return $y - $x; }); show('closure fn', $a);
function by_len(string $x, string $y): int { return strlen($x) - strlen($y); }
$a = ['ccc', 'a', 'bb', 'dd', 'e']; usort($a, 'by_len'); show('named fn', $a);
class Cmp { public static function s(int $x, int $y): int { return $x <=> $y; } public function i(int $x, int $y): int { return $y <=> $x; } }
$a = $b; usort($a, 'Cmp::s'); show('static method str', $a);
$a = $b; usort($a, ['Cmp', 's']); show('static method arr', $a);
$a = $b; usort($a, [new Cmp, 'i']); show('inst method', $a);
$a = $b; usort($a, (new Cmp)->i(...)); show('fcc', $a);

// nested arrays and objects through usort
$nested = [[3, 'c'], [1, 'z'], [2, 'b'], [1, 'a'], [3, 'a']];
usort($nested, fn($x, $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]); echo json_encode($nested), "\n";
sort($nested); echo json_encode($nested), "\n";
rsort($nested); echo json_encode($nested), "\n";
$objs = [];
foreach ([5, 3, 8, 3, 1] as $i => $v) { $o = new stdClass; $o->v = $v; $o->i = $i; $objs[] = $o; }
usort($objs, fn($x, $y) => $x->v <=> $y->v);
echo implode(' ', array_map(fn($o) => $o->v . ':' . $o->i, $objs)), "\n";
sort($objs); echo implode(' ', array_map(fn($o) => $o->v . ':' . $o->i, $objs)), "\n";

// key association
$m = ['d' => 4, 'b' => 2, 'a' => 3, 'c' => 1, 'e' => 3];
$a = $m; asort($a); show('asort', $a);
$a = $m; arsort($a); show('arsort', $a);
$a = $m; ksort($a); show('ksort', $a);
$a = $m; krsort($a); show('krsort', $a);
$a = $m; uasort($a, fn($x, $y) => $x <=> $y); show('uasort', $a);
$a = $m; uksort($a, fn($x, $y) => strcmp($y, $x)); show('uksort', $a);
$a = $m; asort($a, SORT_STRING); show('asort str', $a);
$a = $m; ksort($a, SORT_STRING | SORT_FLAG_CASE); show('ksort ci', $a);
$sk = ['b' => 'x', 'B' => 'y', 'a' => 'z', 'A' => 'w'];
$a = $sk; asort($a, SORT_STRING | SORT_FLAG_CASE); show('asort ci', $a);
$a = $sk; ksort($a, SORT_STRING | SORT_FLAG_CASE); show('ksort ci2', $a);
$a = $sk; arsort($a); show('arsort2', $a);
$ik = [10 => 'a', 9 => 'b', 100 => 'c', 1 => 'd'];
$a = $ik; ksort($a); show('ksort int', $a);
$a = $ik; ksort($a, SORT_STRING); show('ksort int as str', $a);
$a = $ik; krsort($a); show('krsort int', $a);
$a = $ik; asort($a); show('asort int-keyed', $a);

// references in the array
$r = ['pear', 'apple', 'fig', 'kiwi'];
$ref = &$r[1];
sort($r, SORT_STRING);
show('ref sorted', $r);
$ref2 = &$r[0];
usort($r, 'strcmp');
show('ref usorted', $r);
// (a write through the reference after the sort: tests/aot/repro/wrong/sort_reference_element.php, #893)
unset($ref, $ref2);

// by-reference sort through a function parameter and a property
function sortIt(array &$x): void { sort($x, SORT_STRING); }
$p = ['q', 'w', 'e']; sortIt($p); show('by ref', $p);
class Holder { public array $items = ['z', 'y', 'x']; public static array $st = ['3', '22', '1']; }
$h = new Holder; sort($h->items, SORT_STRING); show('prop', $h->items);
rsort(Holder::$st, SORT_STRING); show('static prop', Holder::$st);

// strings built at run time (not literals), with embedded NULs and high bytes
$bin = ["a\0b", "a\0a", "a", "\xff", "\x80z", "a\0", "b"];
$a = $bin; sort($a, SORT_STRING); echo json_encode(array_map('bin2hex', $a)), "\n";
$a = $bin; rsort($a, SORT_STRING | SORT_FLAG_CASE); echo json_encode(array_map('bin2hex', $a)), "\n";
$a = $bin; usort($a, 'strcmp'); echo json_encode(array_map('bin2hex', $a)), "\n";
