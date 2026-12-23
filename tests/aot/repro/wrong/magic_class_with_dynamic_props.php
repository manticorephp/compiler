<?php
// A class with dynamic properties and magic methods skips __get for a missing property and asks __isset for a stored one
// issue: #982
#[AllowDynamicProperties]
class M { public function __get($n) { echo "get "; return "g"; } public function __isset($n) { echo "isset "; return true; } }
function f() { $m = new M; $m->a = "stored"; var_dump(isset($m->a)); echo $m->b, "\n"; }
f();
