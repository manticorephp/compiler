<?php
// `unset($a['q']['r'])` on an erased (json_decode) array whose level 'q' is missing raises "Cannot unset offset in a non-array variable" instead of doing nothing.
// issue: #843
function erased(): array { return json_decode('{"x":{"y":1,"z":2},"w":3}', true); }
$f = function () { $a = erased(); unset($a['x']['y']); unset($a['q']['r']); echo json_encode($a), "\n"; };
try { $f(); } catch (Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
