<?php
// Calling a by-reference returning method through an array callable crashes the LLVM backend
// issue: #993
class C { private int $y = 1; public function &m(): int { return $this->y; } }
function h(mixed $callee): void { echo $callee(), "\n"; }
h([new C(), "m"]);
