<?php
// foreach over generators reads the current word directly: keys, sent values, arrays / null / floats, yield from, finally on break, a finished generator, a closure generator
function g1(int $n) { for ($i = 0; $i < $n; $i++) { yield $i => "v$i"; } return 'r'; }
function g2() { $x = yield 1; echo "got $x\n"; yield [1, 2]; yield null; yield 2.5; }
function g3() { yield from g1(3); yield 'end'; }
function g4() { try { yield 1; yield 2; } finally { echo "fin\n"; } }
foreach (g1(4) as $k => $v) { echo "$k=$v "; } echo "\n";
foreach (g2() as $v) { echo json_encode($v), ' '; } echo "\n";
foreach (g3() as $k => $v) { echo "$k:$v "; } echo "\n";
foreach (g4() as $v) { echo $v; break; } echo "\n";
$g = g1(2); foreach ($g as $v) { echo $v; } echo $g->getReturn(), "\n";
try { foreach ($g as $v) {} } catch (Exception $e) { echo $e->getMessage(), "\n"; }
$s = 0; foreach ((function () { for ($i = 0; $i < 1000; $i++) { yield $i * 2; } })() as $v) { $s += $v; } echo $s, "\n";
