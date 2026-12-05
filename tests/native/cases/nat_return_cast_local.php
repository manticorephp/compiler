<?php
// `return (string)$t` of an owned local: the cast is the local's own word, which the return's drops must not clear.
function viaReturn(int $i): string { $t = "r" . $i; return (string)$t; }
/** @return int[] */
function arr(int $i): array { $a = [$i, $i + 1]; return (array)$a; }
$rs = [];
for ($i = 0; $i < 3; $i++) { $rs[] = viaReturn($i); }
echo implode(",", $rs), ' ', implode(",", arr(4)), "\n";
