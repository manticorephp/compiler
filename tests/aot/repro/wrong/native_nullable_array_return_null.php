<?php
// Native: a `?array` function returning a local that is null on one path raises "Return value must be of type ?array, null returned"
// issue: #795
// @native
function ee(int $t): ?array { $out = null; if ($t === 7) { $out = [1]; } return $out; }
var_dump(ee(7), ee(3));
