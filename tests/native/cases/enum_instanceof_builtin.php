<?php
// instanceof UnitEnum / BackedEnum: as an `if` condition on a mixed, and on an `object` operand
enum E: string { case A = 'aa'; }
enum U { case X; }
class C {}
function m(mixed $v): void { if ($v instanceof BackedEnum) { echo "backed "; } if ($v instanceof UnitEnum) { echo "unit"; } echo "\n"; }
function o(object $v): void { var_dump($v instanceof BackedEnum, $v instanceof UnitEnum, is_subclass_of($v, 'UnitEnum')); }
foreach ([E::A, U::X, new C] as $v) { m($v); o($v); }
