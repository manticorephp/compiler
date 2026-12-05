<?php
// @nbe-openssl
interface Marker {}
class Base implements Marker {}
class Derived extends Base {}
$on = (bool)getenv('PATH');
var_dump(is_a('Derived', 'Marker', true), is_subclass_of('Derived', 'Marker'), is_a('Derived', 'Base', $on), is_a(new Derived(), 'Other', $on));
var_dump(strlen(12345), strlen(true), strtoupper(5), str_repeat(7, 2));
try { strlen('a', 'b'); } catch (ArgumentCountError $e) { echo $e->getMessage(), "\n"; }
$f = 'STRTOUPPER';
echo $f('mixed'), "\n";
class Pt { public function __construct(public int $x = 1, public int $y = 2) {} }
$args = [5];
$p = new Pt(...$args);
echo $p->x, ',', $p->y, "\n";
final class Pool2 { public static function make(): object { $cls = 'Pt'; $g = function () use ($cls): object { return new $cls(3, 4); }; return $g(); } }
echo Pool2::make()->y, "\n";
