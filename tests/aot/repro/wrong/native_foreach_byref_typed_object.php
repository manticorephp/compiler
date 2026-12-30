<?php
// A by-reference foreach over a typed object is refused by the native backend instead of writing through to its properties.
// issue: #1174
// @native
class P { public int $a = 1; public string $s = 'x'; }
function bump(P $p): void { foreach ($p as $k => &$v) { $v = $k . 'z' === 'az' ? 5 : 'y'; } unset($v); }
$p = new P; bump($p); echo $p->a, $p->s, "\n";
