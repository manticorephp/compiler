<?php
// An untyped array of strings stored into an array property whose element type was inferred as int reads back as zeros natively.
// issue: #1136
class P { public array $m = []; }
function put(P $o, int $i) { $o->m["p$i"] = $i; }
function get(array $a, P $o) { $o->m = $a; return $o->m['p1'] ?? 0; }
$o = new P;
put($o, 3);
echo json_encode($o->m), json_encode(get(['p1' => 'v1', '1' => 'w1'], $o)), "\n";
