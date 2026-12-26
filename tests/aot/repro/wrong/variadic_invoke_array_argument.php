<?php
// an array literal passed to a variadic __invoke prints as a garbage float on the LLVM backend
// issue: #1112
class Inv { public function __invoke(...$v): string { return json_encode($v); } }
function call(Inv $i): string { return $i([1, 2]); }
echo call(new Inv), "\n";
