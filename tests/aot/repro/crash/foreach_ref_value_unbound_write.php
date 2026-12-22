<?php
// A by-ref foreach value written after the loop over an empty array segfaults (LLVM backend).
function c(array $r) { foreach ($r as &$v) { $v *= 2; } $v = 9; return $r; }
echo json_encode(c([])), "\n";
