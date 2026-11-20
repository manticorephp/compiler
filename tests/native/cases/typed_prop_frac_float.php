<?php
// A fractional float into an int property / return: php deprecates and truncates, Manticore throws (TypeError, php's text).
class C { public int $p = 0; }
function half(int $n): int { return $n / 2; }
function frac(float $f): int { return $f; }
$c = new C;
$v = 4.5 + (float)count($argv) - 1.0;
try { $c->p = $v; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
var_dump($c->p);
$c->p = 3.0; var_dump($c->p);
$c->p = $v - 0.5; var_dump($c->p);
try { var_dump(frac($v)); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
var_dump(frac(8.0));
var_dump(half(4));
