<?php
// `static $cache; $r = $cache[$name] ??= new C(...)`: an untyped static array cache of objects
class Req { public string $a = ''; public int $b = 0; }
class Box { public function __construct(public string $n) {} }
function setProperty(Req $request, string $name, mixed $value): void
{
    static $cache;
    $r = $cache[$name] ??= new \ReflectionProperty(Req::class, $name);
    $r->setRawValue($request, $value);
}
function box(string $n): Box
{
    static $boxes;
    return $boxes[$n] ??= new Box($n);
}
$q = new Req;
setProperty($q, 'a', 'x'); setProperty($q, 'b', 3); setProperty($q, 'a', 'y');
var_dump($q, box('p') === box('p'), box('q')->n);
function f(string $k): int { static $c; $c[$k] = ($c[$k] ?? 0) + 1; return $c[$k]; }
function g(string $k): int { static $c = []; return $c[$k] ??= strlen($k); }
echo f('a'), f('a'), f('b'), g('xy'), g('xy'), "\n";
