<?php
// Null in array slots stays null natively (`[]` is the null buffer there): ?array properties, array locals set to null, empty pops.
class Bag {
    public ?array $items = null;
    private array|null $map = null;
    /** @var int[]|null */
    public ?array $ints = null;
    public ?array $late;
    public function add(string $k, int $v): void { $this->map[$k] = $v; $this->items[] = $k; }
    public function map(): ?array { return $this->map; }
    public function reset(): void { $this->map = null; }
    public function fill(mixed $v): void { $this->items = $v; }
}
$b = new Bag;
var_dump($b->items, $b->map(), $b->items === null, isset($b->items), $b->items ?? 'dflt');
$b->add('a', 1); $b->add('b', 2);
var_dump($b->items, $b->map(), count($b->map()));
$b->reset();
var_dump($b->map(), is_null($b->map()), is_array($b->map()));
$b->ints = [];
var_dump($b->ints, $b->ints === null, $b->ints === []);
$b->ints = null;
var_dump($b->ints);
foreach ([[1, 2], null, [], 'str'] as $v) {
    try { $b->fill($v); var_dump($b->items); } catch (TypeError $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
try { var_dump($b->late); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
$b->late = [3];
$b->late[] = 4;
var_dump($b->late);
function pick(bool $c): void
{
    $r = null;
    if ($c) { $r = [1, 2]; }
    var_dump($r, $r === null);
    $s = [5];
    for ($i = 0; $i < 2; $i++) { if ($i === 1) { $s = null; } }
    var_dump($s);
}
pick(true); pick(false);
$st = [[1], []];
var_dump(array_pop($st), array_pop($st), array_pop($st));
$q = [['x' => 1]];
while (($e = array_shift($q)) !== null) { var_dump($e); }
var_dump($e);
class Deco {
    private ?array $d = null;
    public function set(string $id, ?string $inner, int $p): void { $this->d = [$id, $inner]; $this->d[] = $p; }
    public function get(): ?array { return $this->d; }
}
$dc = new Deco(); $dc->set('c', null, 4);
$g = $dc->get();
echo $g[0], ' ', $g[1] ?? '-', ' ', $g[2], "\n";
$w = null;
/** @param array<string, mixed> $c
 *  @return array<string, mixed> */
function resolveOpts(array $c): array { return $c + ['s' => 'enforce', 'p' => true]; }
function viaErased(array $in): array { return resolveOpts($in); }
var_dump(viaErased(['s' => 'remove']));
