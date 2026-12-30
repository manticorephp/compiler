<?php
// Unsetting a referenced property during a by-reference call that was given it frees the box the call writes back into
// issue: #1182
class Q { public string $s = "x"; }
function f(string &$x, Q $q): void { unset($q->s); $x = str_repeat("a", 40); }
for ($i = 0; $i < 20000; $i++) { $q = new Q; $r = &$q->s; unset($r); f($q->s, $q); $k = [str_repeat("b", 40), str_repeat("c", 40)]; }
echo "ok\n";
