<?php
// Method calls on a cell receiver through the method-name table (docs/design/native/name-tables.md):
// many classes, visibility from scopes, inherited private, __call, static via instance, defaults, errors.
// @nbe-mtab-all

abstract class Shape
{
    public function __construct(protected int $n) {}
    public function area(int $k = 1): int { return $this->n * $k; }
    protected function secret(): string { return 'shape-secret ' . static::class; }
    private function own(): string { return 'shape-own ' . static::class; }
    public function viaParent(mixed $o): string { return $o->own() . ' / ' . $o->secret(); }
    public static function make(int $n): string { return 'made ' . $n; }
}
class Sq extends Shape { public function area(int $k = 1): int { return $this->n * $this->n * $k; } }
class Tri extends Shape { public function area(int $k = 1): int { return intdiv($this->n * $this->n, 2) * $k; } }
class Circ extends Shape { public function area(int $k = 1): int { return 3 * $this->n * $this->n * $k; } protected function secret(): string { return 'circ-secret'; } }
class Hex extends Shape {}
class Pent extends Shape { public function area(int $k = 1): int { return 5 * $this->n * $k; } }
class Magic
{
    public function __call(string $name, array $args): string { return 'magic ' . $name . '(' . implode(',', $args) . ')'; }
    private function hidden(): string { return 'hidden'; }
}
class Other
{
    public function poke(mixed $o): string { return $o->secret(); }
    public function priv(mixed $o): string { return $o->own(); }
}
class Lock { private function own(): string { return "lock"; } }
class Typed { public function twice(int $x): int { return 2 * $x; } public function need(int $a, int $b): int { return $a + $b; } }

function area(mixed $o, int $k): int { return $o->area($k); }
function area1(mixed $o): int { return $o->area(); }
function call(mixed $o): string { return $o->hidden(); }
function call2(mixed $o, int $x): string { return $o->undefinedOne($x, 'b'); }
function mk(mixed $o): string { return $o->make(7); }
function twice(mixed $o, mixed $v): mixed { return $o->twice($v); }
function need(mixed $o): mixed { return $o->need(1); }
function sideEffect(): int { echo "arg evaluated\n"; return 1; }
function undef(mixed $o): mixed { return $o->nope(sideEffect()); }

$shapes = [new Sq(3), new Tri(4), new Circ(2), new Hex(5), new Pent(6), new Sq(2)];
$sum = 0;
for ($i = 0; $i < 30; $i++) {
    $o = $shapes[$i % 6];
    $sum += area($o, $i % 3) + area1($o);
}
echo $sum, "\n";
echo $shapes[0]->viaParent($shapes[2]), "\n";
echo $shapes[1]->viaParent($shapes[3]), "\n";
echo call(new Magic()), "\n";
echo call2(new Magic(), 5), "\n";
echo mk($shapes[4]), "\n";
echo twice(new Typed(), 21), "\n";
echo twice(new Typed(), '4'), "\n";
foreach ([fn() => twice(new Typed(), 'x'), fn() => need(new Typed()), fn() => undef(new Typed()), fn() => area(null, 1), fn() => area(42, 1),
          fn() => (new Other())->poke($shapes[0]), fn() => (new Other())->priv($shapes[1]), fn() => call(new Typed()), fn() => $shapes[0]->secret(),
          fn() => call2(new Typed(), 1), fn() => $shapes[0]->viaParent(new Lock())] as $f) {
    try {
        echo $f(), "\n";
    } catch (Throwable $e) {
        echo get_class($e), ': ', preg_replace('/called in .* on line \d+/', 'called in F', $e->getMessage()), "\n";
    }
}
