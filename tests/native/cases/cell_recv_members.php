<?php
// Method calls, property reads / writes / isset / unset on a mixed receiver: class-id dispatch, boxed results,
// __get / __set / __isset / __unset / __call, and php's Errors for non-objects, undefined members and visibility.
class A
{
    public int $n = 1;
    public string $s = "a";
    public $u = null;
    private int $secret = 7;
    protected int $prot = 8;
    public function m(int $x): int { return $x + $this->n; }
    public function name(): string { return "A" . $this->s; }
    private function hidden(): int { return 1; }
    public function self(): A { return $this; }
    public function nothing(): void { echo "A::nothing\n"; }
    public function getSecret(mixed $o): int { return $o->secret; }
}

class B
{
    public float $n = 2.5;
    public array $s = [1, 2];
    public function m(int $x): string { return "B" . $x; }
    public function name(): string { return "B"; }
}

class Magic
{
    /** @var array<string, mixed> */
    private array $d = [];
    public function __get(string $k): mixed { return $this->d[$k] ?? "no-" . $k; }
    public function __set(string $k, mixed $v): void { echo "set $k\n"; $this->d[$k] = $v; }
    public function __isset(string $k): bool { return isset($this->d[$k]); }
    public function __unset(string $k): void { echo "unset $k\n"; unset($this->d[$k]); }
    public function __call(string $m, array $a): mixed { return $m . ":" . \count($a); }
}

function pick(int $i): mixed
{
    return match ($i) { 0 => new A(), 1 => new B(), 2 => new Magic(), 3 => 42, 4 => null, 5 => "str", 6 => [1], default => 1.5 };
}

for ($i = 0; $i < 3; $i++) {
    $o = pick($i);
    var_dump($o->m(5));
    echo $o->name(), "\n";
}
$a = pick(0);
var_dump($a->n, $a->s, $a->u);
$a->n = 10;
$a->s = "zz";
$a->u = [1, 2, 3];
var_dump($a->m(1), $a->name(), $a->u);
var_dump(isset($a->n), isset($a->u), isset($a->missing), isset($a->secret));
$a->u = null;
var_dump(isset($a->u));
var_dump($a->self()->n);
$a->nothing();
var_dump($a->getSecret($a));

$b = pick(1);
var_dump($b->n, $b->s);
$b->n = 4.25;
var_dump($b->n);

$g = pick(2);
$g->k = "v";
var_dump($g->k, $g->other, isset($g->k), isset($g->zz));
unset($g->k);
var_dump(isset($g->k));
var_dump($g->anything(1, 2, 3));

$x = pick(3);
var_dump(isset($x->p));
unset($x->p);

for ($i = 3; $i < 8; $i++) {
    $v = pick($i);
    try { $v->m(1); } catch (\Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
    try { echo $v->p; } catch (\Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
    try { $v->p = 1; } catch (\Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
}
try { $a->undefinedMethod(); } catch (\Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { $a->hidden(); } catch (\Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { echo $a->secret; } catch (\Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { echo $a->prot; } catch (\Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { $a->secret = 1; } catch (\Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { echo $a->nope; } catch (\Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { $b->nope = 1; } catch (\Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
echo "done\n";
