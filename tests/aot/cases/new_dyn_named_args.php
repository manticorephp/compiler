<?php
// `new $c(...)` with named arguments binds them by the constructor's parameter names (#833).
class K { public function __construct(public int $a = 1, public int $b = 2) {} }
class Plain { public int $v = 5; }
$k = $argc > 0 ? 'K' : 'X';
$p = $argc > 0 ? 'Plain' : 'X';
$o = new $k(b: 7);
echo $o->a, $o->b, "\n";
$o = new $k(5, b: 9);
echo $o->a, $o->b, "\n";
try { new $k(z: 7); } catch (Error $e) { echo $e->getMessage(), "\n"; }
try { new $p(x: 1); } catch (Error $e) { echo $e->getMessage(), "\n"; }
echo get_class(new $p()), "\n";
$o = (new ReflectionClass($k))->newInstanceArgs(['b' => 8]);
echo $o->a, $o->b, "\n";
try { (new ReflectionClass($k))->newInstanceArgs(['z' => 8]); } catch (Error $e) { echo $e->getMessage(), "\n"; }
$o = (new ReflectionClass($k))->newInstanceArgs([4, 6]);
echo $o->a, $o->b, "\n";
$o = (new ReflectionClass($k))->newInstance(b: 3);
echo $o->a, $o->b, "\n";
