<?php
// A string stored through an erased receiver into a property array whose element type was inferred as an object crashes natively.
// issue: #1135
class G { public array $s = []; }
function typed(int $n): int { $g = new G; for ($i = 0; $i < $n; $i++) { $g->s['b'] = new ArrayObject([$i]); } return count($g->s); }
function mk($g, $i) { return $g->s['b'] = "s$i"; }
function run(int $n): string { $g = new G; $x = ''; for ($i = 0; $i < $n; $i++) { mk($g, $i); $x = mk($g, $i); } return $x; }
echo typed(3), ' ', run(50), "\n";
