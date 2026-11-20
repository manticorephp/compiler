<?php
// `new $cls(...)` through the class registry: names, arguments, php's Errors
// @nbe-openssl
interface I {}
trait T {}
enum E { case A; }
abstract class A {}
class P
{
    private function __construct(public string $tag = 'p') {}
    public static function make(): P { $c = 'P'; return new $c('inside'); }
}
class C
{
    public function __construct(public int $x = 1, public string $s = 'd') {}
}
class D extends C
{
    public array $log = [];
}
class Box
{
    public function __construct(public mixed $v) {}
}

foreach (['I', 'T', 'E', 'A', 'P', 'Nope', '\\C', 'c', 'D'] as $n) {
    try {
        $o = new $n();
        echo get_class($o), ' ', $o->x, ' ', $o->s, "\n";
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
foreach ([5, null, 1.5] as $n) {
    try {
        new $n();
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
$c = 'C';
$o = new $c(7, 'seven');
echo $o->x, ' ', $o->s, "\n";
$o = new $c('42');
echo $o->x, "\n";
try {
    new $c('x');
} catch (TypeError $e) {
    echo get_class($e), "\n";
}
$args = [3, 'three'];
$o = new $c(...$args);
echo $o->x, ' ', $o->s, "\n";
$o2 = new $o(9);
echo get_class($o2), ' ', $o2->x, "\n";
echo P::make()->tag, "\n";
$b = 'Box';
$bx = new $b([1, 2, 3]);
echo count($bx->v), "\n";
$bx = new $b(new C(5));
echo $bx->v->x, "\n";
$ao = 'ArrayObject';
$a = new $ao([1, 2, 3]);
echo count($a), "\n";
$classes = ['C', 'D', 'Box'];
foreach ($classes as $k) {
    $x = $k === 'Box' ? new $k('v') : new $k(2);
    echo get_class($x), "\n";
}
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $x = new $b("s$i");
    $y = new $c($i, 'n');
}
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat\n" : "leak\n";
