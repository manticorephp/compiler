<?php
// PHP 8.6: #[\Override] on class constants and enum cases; members of a trait answer to the using class
interface I { const Y = 1; } class P { const X = 1; private const Z = 1; }
class B extends P implements I { #[\Override] const X = 2; #[\Override] const Y = 3; }
enum E: int implements I { #[\Override] case Y = 5; }
trait T { #[\Override] const X = 4; } class U extends P { use T; }
echo B::X, B::Y, E::Y->value, U::X, "\n";
trait M { #[\Override] public function f() { echo "f"; } #[\Override] public int $p = 0; }
class Base { public function f() {} public int $p = 0; }
class Uses extends Base { use M; }
(new Uses)->f(); echo "\n";
