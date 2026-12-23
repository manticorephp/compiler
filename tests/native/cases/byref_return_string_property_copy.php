<?php
// The value of a by-reference returning method is a copy: a string property read through it was freed under the property.
class Q { public string $s = ''; function &get() { return $this->s; } }
function t(Q $q, string $s) { $q->s = $s . str_repeat('v', 200); $x = $q->get(); $n = strlen($q->get()); $x .= 'w'; return $n + strlen($x) + strlen($q->s); }
$q = new Q; $t = 0; for ($i = 0; $i < 20000; $i++) { $t += t($q, 'abc'); } echo $t, "\n";
