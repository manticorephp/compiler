<?php
// A cycle through an array two slots share (copy-on-write: Doctrine's PersistentCollection snapshot) is collected; an
// array something live still shares keeps its objects.
class Comment { public ?Post $post = null; public array $meta = []; }
class Items { public array $el = []; public array $snap = []; public ?object $owner = null; public mixed $any = null; }
class Post { public ?Items $c = null; public string $t = ''; public array $same = []; }
class Dtor { public array $a = []; public array $b = []; public static ?array $saved = null; function __construct(public int $i) {}
    function __destruct() { if ($this->i === 5) { self::$saved = $this->a; } } }
function mk(int $i, int $shape): Items
{
    $p = new Post(); $p->t = str_repeat('t', 100) . $i;
    $l = new Items(); $l->owner = $p; $p->c = $l;
    for ($k = 0; $k < 3; $k++) { $c = new Comment(); $c->post = $p; $c->meta = ['n' => [$p, "s$i"]]; $l->el["k$k"] = $c; }
    if ($shape > 0) { $l->snap = $l->el; }
    if ($shape > 1) { $l->any = [[$l->el, $l->snap], $l]; foreach ($l->el as $c) { $c->meta = $l->el; } $p->same = $l->any; }
    return $l;
}
function run(int $n, int $shape): int
{
    for ($i = 0; $i < $n; $i++) { mk($i, $shape); if ($i % 200 === 199) { gc_collect_cycles(); } }
    return $n;
}
function alive(): string
{
    $keep = [];
    for ($i = 0; $i < 40; $i++) { $l = mk($i, $i % 3); if ($i % 10 === 0) { $keep[] = $l->el; } unset($l); gc_collect_cycles(); }
    $r = '';
    foreach ($keep as $el) { foreach ($el as $k => $c) { $r .= $k . \strlen($c->post->t) . \count($c->post->c->el) . \count($c->post->c->snap) . ' '; } }
    return $r;
}
echo alive(), "\n";
for ($i = 0; $i < 10; $i++) { $d = new Dtor($i); $d->a = [$d, new Dtor(-1)]; $d->b = $d->a; unset($d); }
gc_collect_cycles();
echo \count(Dtor::$saved), Dtor::$saved[0]->i, Dtor::$saved[1]->i, \count(Dtor::$saved[0]->b), "\n";
foreach ([0, 1, 2] as $shape) {
    run(400, $shape);
    $m = memory_get_peak_usage();
    echo $shape, ' ', run(20000, $shape), ' ', memory_get_peak_usage() - $m < 1000000 ? 'flat' : 'grows', "\n";
}
