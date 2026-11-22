<?php
function sp(array $a) { return [...$a, 'k' => 'v', ...['x' => 1, 2], 'k2' => 3]; }
var_dump(sp([10, 'k' => 'old']));
class NoCtor { public int $n = 4; }
function side(string $s) { echo "side($s) "; return $s; }
$o = new NoCtor(side('a'), side('b'));
echo $o->n, "\n";
