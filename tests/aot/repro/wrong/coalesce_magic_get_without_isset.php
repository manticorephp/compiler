<?php
// `$p->zz ?? d` on a class with __get but no __isset skips __get and yields the default.
// issue: #1159
class M { public function __get($n) { echo "get $n\n"; return 5; } }
$p = new M;
echo $p->zz ?? 7, "\n";
