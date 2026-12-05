<?php
// Locals the front end types differently at different stores (string / false / cell, a string re-boxed at a join, a
// loop value re-bound), a string offset write on such a local, a Monomorphize clone's impossible type-test arm, an
// empty-array arm of a typed conditional.
function enc(string $s): string|false { return $s === '' ? false : strtoupper($s); }
function joined(array $o) { $r = false; if (count($o) > 1) { $r = implode(',', $o); } return $r; }
var_dump(joined([1]), joined([1, 2]));
$g = enc('abc');
$g = $g . 'd';
$b = $g;
$b[1] = 'x';
echo $b, ' ', $g, "\n";
$z = enc('hello');
$c2 = $z;
$c2[strlen($c2) - 1] = chr(ord($c2[strlen($c2) - 1]) ^ 1);
echo $c2, ' ', $z, "\n";
function opt(array $options): string
{
    if (!array_key_exists('d', $options)) { return ''; }
    $d = $options['d'];
    if (is_string($d)) { return $d; }
    if (!is_array($d)) { throw new TypeError('bad option'); }
    $s = '';
    foreach ($d as $e) { $s .= (string)$e; }
    return $s;
}
var_dump(opt(['d' => 'abc']), opt(['d' => ['a', 'b']]), opt([]));
try { opt(['d' => 5]); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
function lines(string $c): int
{
    $n = 0;
    foreach (explode("\n", $c) as $line) {
        $h = strpos($line, '#');
        if ($h !== false) { $line = substr($line, 0, $h); }
        $n += strlen(trim($line));
    }
    return $n;
}
echo lines("ab#c\nd e\n#x"), "\n";
/** @return array<string, int> */
function stats(bool $on): array { return $on ? ['a' => 1] : []; }
var_dump(stats(false), stats(true));
