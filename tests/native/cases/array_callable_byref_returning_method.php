<?php
// A by-reference returning method reached by an erased receiver or an array callable yields its value, per dispatch arm.
class C { private int $y = 1; private string $z = "z"; public function &m(): int { return $this->y; } public function &s(): string { return $this->z; } }
class E { public function m(): int { return 2; } public function s(): string { return "e"; } }
function o(mixed $o): void { echo $o->m(), $o->s(), "\n"; $a = $o->m(); $a++; echo $a, $o->m(), "\n"; }
function h(mixed $callee): void { echo $callee(), "\n"; }
for ($i = 0; $i < 3; $i++) { o(new C); o(new E); h([new C, "m"]); h([new C, "s"]); h([new E, "s"]); }
