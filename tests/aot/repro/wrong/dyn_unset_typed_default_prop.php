<?php
// unset($o->$name) of a typed property with a default leaves the old value readable instead of uninitialized
// issue: #952
class Box { public string $s = 'str'; }
function del(object $o, string $p): void { unset($o->$p); }
function rd(object $o, string $p): string { try { return var_export($o->$p, true); } catch (\Error $e) { return $e->getMessage(); } }
$b = new Box(); del($b, 's'); echo rd($b, 's'), "\n";
