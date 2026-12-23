<?php
// An object or closure passed from a global is freed inside the callee when the callee clears that global.
// issue: #1040
class O { public string $n; public function __construct(string $c) { $this->n = str_repeat($c, 4); } }
function take(O $o): string { global $g; $g = null; $j = new O('j'); return $o->n; }
$g = new O('i');
echo take($g), "\n";
