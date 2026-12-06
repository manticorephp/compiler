<?php
// Dynamic-name store / unset helpers are shared program-wide by (scope, shape): functions of one shape but different
// scope (class A's method, class B's method, a plain function, a bound and an unbound closure) must not share a body.
class A
{
    private int $p = 1;
    protected int $q = 2;
    public int $r = 3;
    public function set(object $o, string $n, mixed $v): void { $o->$n = $v; }
    public function un(object $o, string $n): void { unset($o->$n); }
    public function show(): string { return $this->p . $this->q . $this->r; }
}
class B
{
    private int $p = 10;
    protected int $q = 20;
    public int $r = 30;
    public function set(object $o, string $n, mixed $v): void { $o->$n = $v; }
    public function un(object $o, string $n): void { unset($o->$n); }
    public function show(): string { return $this->p . $this->q . $this->r; }
}
class C extends A
{
    public function set2(object $o, string $n, mixed $v): void { $o->$n = $v; }
}
function setp(object $o, string $n, mixed $v): void { $o->$n = $v; }
function unp(object $o, string $n): void { unset($o->$n); }

function t(callable $f): void
{
    try {
        $f();
        echo "ok\n";
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}

$a = new A;
$b = new B;
$c = new C;
foreach (['p', 'q', 'r'] as $n) {
    echo "-- $n\n";
    t(fn() => $a->set($a, $n, 5));
    t(fn() => $b->set($a, $n, 6));
    t(fn() => $a->set($b, $n, 7));
    t(fn() => $b->set($b, $n, 8));
    t(fn() => $c->set2($a, $n, 9));
    t(fn() => setp($a, $n, 4));
    t(fn() => setp($b, $n, 4));
    echo $a->show(), ' ', $b->show(), "\n";
}
foreach (['q', 'r', 'p'] as $n) {
    echo "-- unset $n\n";
    t(fn() => $b->un($a, $n));
    t(fn() => unp($a, $n));
    t(fn() => $a->un($b, $n));
    t(fn() => $a->un($a, $n));
    t(fn() => $b->un($b, $n));
}

$st = function (object $o, string $n, mixed $v): void { $o->$n = $v; };
$un = function (object $o, string $n): void { unset($o->$n); };
$bst = Closure::bind(function (object $o, string $n, mixed $v): void { $o->$n = $v; }, null, A::class);
$bun = Closure::bind(function (object $o, string $n): void { unset($o->$n); }, null, B::class);
$a = new A;
$b = new B;
echo "-- closures\n";
t(fn() => $st($a, 'p', 1));
t(fn() => $bst($a, 'p', 1));
t(fn() => $st($a, 'r', 1));
t(fn() => $un($b, 'q'));
t(fn() => $bun($b, 'q'));
t(fn() => $un($a, 'r'));

$o = new stdClass;
setp($o, 'x', 1);
(new A)->set($o, 'y', 2);
(new B)->set($o, 'z', 3);
unp($o, 'x');
(new A)->un($o, 'y');
var_dump($o);
