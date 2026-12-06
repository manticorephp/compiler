<?php
// new $c through the cached constructor row: public / inherited / none / private (scope) / abstract / interface / named args
abstract class Base { public function __construct(public int $a = 1, public int $b = 2) {} }
class Kid extends Base {}
class Plain { public int $x = 5; }
class Priv { private function __construct() {} public static function make(): Priv { $c = 'Priv'; return new $c(); } }
abstract class Abs {}
interface Ifc {}
$out = [];
foreach (['Kid', 'Plain', '\\Kid', 'kid', 'Priv', 'Abs', 'Ifc', 'Nope', 'Kid', 'Priv'] as $c) {
    for ($k = 0; $k < 2; $k++) {
        try {
            $o = new $c(7, 9);
            $out[] = get_class($o) . ':' . json_encode($o);
        } catch (Error $e) {
            $out[] = $e->getMessage();
        }
    }
}
$out[] = get_class(Priv::make());
$out[] = get_class(Priv::make());
echo implode("\n", $out), "\n";
