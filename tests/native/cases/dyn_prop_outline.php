<?php
// dynamic-name property stores (statements) share one helper per function and shape: scope, errors, lines, traces stay php's
class P {
    public int $n = 0;
    public ?string $s = null;
    private int $secret = 1;
    protected $prot = 'p';
    public readonly int $ro;
    public function __construct() { $this->ro = 5; }
    public function setIn(string $k, mixed $v): void
    {
        $this->$k = $v;
    }
    public function get(): array { return [$this->n, $this->s, $this->secret, $this->prot]; }
}
class M {
    public array $log = [];
    public function __set($k, $v) { $this->log[] = "$k=" . json_encode($v); }
}
class B extends P {}

function set(object $o, string $k, mixed $v): void
{
    $o->$k = $v;
    $o->$k = $v;
}

function tryIt(callable $f): void
{
    try {
        $f();
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), ' @', $e->getLine(), "\n";
    }
}

$p = new P;
set($p, 'n', 3);
set($p, 's', 'x');
tryIt(fn() => set($p, 'n', 'abc'));
tryIt(fn() => set($p, 'secret', 2));
tryIt(fn() => set($p, 'prot', 2));
tryIt(fn() => set($p, 'ro', 9));
$p->setIn('secret', 7);
$p->setIn('prot', 'q');
tryIt(fn() => $p->setIn('ro', 9));
tryIt(fn() => $p->setIn('n', 'zzz'));
print_r($p->get());
$b = new B;
$b->setIn('n', 11);
print_r($b->get());
$m = new M;
set($m, 'a', 1);
set($m, 'b', [1, 2]);
print_r($m->log);
$s = new stdClass;
set($s, 'dyn', 4);
var_dump($s);
tryIt(fn() => set(new P, 'ro', 1));

function bind(object $o, string $k, array &$refs, mixed $i): void
{
    $o->$k = &$refs[$i];
}
function bindTwo(array $objs, array &$refs, array $names): void
{
    foreach ($names as $i => $name) {
        $objs[0]->$name = &$refs[$i];
        $objs[1]->$name = $refs[$i];
    }
}
$refs = [1, 2, 3];
$q = new stdClass;
bind($q, "a", $refs, 0);
$refs[0] = 9;
var_dump($q->a);
$q->a = 10;
var_dump($refs[0]);
$x = new stdClass;
$y = new stdClass;
$refs = [5, 6];
bindTwo([$x, $y], $refs, ["m", "n"]);
$refs[1] = 60;
$x->m = 50;
var_dump($x->m, $x->n, $y->m, $y->n, $refs);
