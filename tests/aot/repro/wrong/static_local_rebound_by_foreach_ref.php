<?php
// A static local rebound by a by-ref foreach still takes writes meant for the unbound name (LLVM backend).
function st(array $r) { static $v = 1; echo $v; foreach ($r as &$v) { $v *= 2; } $v = 7; return $r; }
echo json_encode(st([])), json_encode(st([1])), json_encode(st([])), "\n";
