<?php
// A by-reference return of a nullable local crashes.
// issue: #1060
function &f(bool $set): ?string { $x = $set ? str_repeat('a', 20) : null; return $x; }
for ($i = 0; $i < 1000; $i++) { $r = f(false); $r = f(true); }
var_dump(f(false), f(true));
