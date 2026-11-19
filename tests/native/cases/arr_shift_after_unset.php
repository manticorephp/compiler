<?php
// array_shift after an unset of the head returns the first LIVE element (the head left a tombstone in slot 0).
function f(): void { $k = explode(".", "a.b"); unset($k[0]); var_dump(array_shift($k)); $j = [1, 2, 3]; unset($j[0]); var_dump(array_shift($j), $j); $p = [1, 2, 3]; unset($p[2]); var_dump(array_pop($p), $p); $m = ["x" => 1, "y" => 2]; unset($m["x"]); var_dump(array_shift($m)); }
f();
