<?php

use Base\Bag;
use Base\BaseError;
use Base\Emitter;
use Base\Kind;
use Base\Leaf;
use Base\Level;
use Base\Model;
use Base\Named;
use Base\Node;
use Base\Sealed;
use Geo\Drawable;
use Geo\Pen;

// ── overrides the library was compiled without ──
class AppNode extends Node
{
    protected int $weight = 4;

    public function __construct(string $l, public int $extra = 9)
    {
        parent::__construct('app-' . $l);
    }

    protected function cost(int $n): int
    {
        return $n * 100 + $this->extra;
    }

    protected function hook(): string
    {
        return 'app-hook/' . parent::hook();
    }

    private function secret(): string
    {
        return 'app-secret';
    }
}

class Square extends Leaf implements Drawable
{
    protected int $side = 3;

    protected function cost(int $n): int
    {
        return $n * $this->side + parent::cost($n);
    }

    public function name(): string
    {
        return 'Square of ' . parent::name();
    }

    public function draw(Pen $p): string
    {
        return $this->label . $p->stroke()->stroke($this->side)->strokes();
    }
}

class AppSquare extends Square
{
    protected int $side = 7;
}

class Crate extends Bag implements Drawable
{
    public string $wood = 'oak';

    public function read(): string
    {
        return $this->wood . ' ' . parent::read() . ' ' . $this->level->up()->value;
    }

    public function draw(Pen $p): string
    {
        return $this->wood;
    }
}

class RedPen extends Pen
{
    protected string $ink = 'red';
}

class Tag implements Named
{
    public function name(): string
    {
        return 'tag';
    }
}

$a = new AppNode('one');
$l = new Leaf('two');
$sq = new AppSquare('three');
echo $a->describe(), "\n", $l->describe(), "\n", $sq->describe(), "\n";
echo $a->append($l->append($sq))->total(), "\n";
echo $a, ' ', $sq, "\n";
$s = new Sealed('s');
$s->n = 6;
echo $s->twice(), ' ', $s->total(), "\n";
echo Node::$made, ' ', Leaf::$made, ' ', Node::log(), "\n";

// ── instanceof and catch over classes of the program ──
echo Base\probe($a), '; ', Base\probe(new Tag()), '; ', Base\probe(new ArrayObject([])), '; ', Base\probe(5), "\n";

class AppError extends BaseError
{
    public function extra(): string
    {
        return 'app-extra';
    }
}

echo Base\guard(function () { throw new AppError('boom'); }), "\n";
echo Base\guard(function () { Base\fail('from lib'); }), "\n";
echo Base\guard(fn() => throw new DomainException('dom')), "\n";
echo Base\guard(fn() => 1), ' ', Base\Trace::$n, "\n";
try {
    Base\fail('through');
} catch (AppError $e) {
    echo "wrong\n";
} catch (RuntimeException $e) {
    echo get_class($e), ' ', $e->getMessage(), ' ', $e->getCode(), "\n";
}
try {
    Base\guard(function () { throw new TypeError('up'); });
} catch (TypeError $e) {
    echo $e->getMessage(), ' ', Base\Trace::$n, "\n";
}

// ── references into the library's slots ──
$b = new Bag();
$r = &$b->count;
$r = 40;
$b->add('p')->add('q');
echo $b->selfBump(), ' ', $r, "\n";
$note = &$b->note;
$note = 'n1';
$items = &$b->items;
$items[] = 'z';
echo $b->read(), "\n";
try {
    $r = 'not a number';
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
unset($r, $note, $items);
function twist(int &$x, float &$y): void
{
    $x = $x * 2;
    $y = $y + 1;
}
twist($b->count, $b->ratio);
echo $b->read(), "\n";
echo $b->late(), "\n";
$b->late = 3;
echo $b->late(), "\n";
unset($b->late);
echo $b->late(), "\n";
foreach ([1, 2, 3] as $b->any) {
}
echo $b->any, ' ', $b->id, "\n";
try {
    $b->id = 4;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}

// ── cycles, clones, destructors ──
class Loud extends Bag
{
    public function __destruct()
    {
        echo 'gone ', $this->id, ' ', $this->count, "\n";
    }
}
function ring(): void
{
    $x = new Loud(11);
    $y = new Bag(12);
    $x->link($y);
}
ring();
echo gc_collect_cycles() > 0 ? "collected\n" : "nothing\n";
$c = clone $b;
$c->add('only-c');
echo $c->read(), ' / ', $b->read(), "\n";
echo var_export($b->same($c), true), var_export($c->same(new Loud(13)), true), var_export((new Loud(14))->same($b), true), "\n";

// ── two libraries ──
$k = new Crate(3);
$k->level = Level::High;
$k->add(1);
echo $k->read(), ' ', $k->level->name, "\n";
var_dump($k instanceof Bag, $k instanceof Named);
echo (new RedPen())->drawAll([$k, $sq, new Square('four')]), "\n";

// ── late static binding ──
class User extends Model
{
    public const TABLE = 'users';

    protected static function hook(Model $m): string
    {
        return '#' . count($m->data);
    }
}
class Admin extends User
{
    public const TABLE = 'admins';

    public static function create(mixed ...$data): static
    {
        return parent::create('adm', ...$data);
    }

    protected static function prefix(int $n, string $sep = '-', string $suffix = '?'): string
    {
        return 'A' . $n . $sep . $suffix;
    }
}
echo User::create(1, 2)->line(), ' ', Admin::create(3)->line(), ' ', Base\Plain::create()->line(), "\n";
echo User::pair(), ' ', Admin::pair(), ' ', Base\Plain::pair(), "\n";
echo User::table(), '; ', Admin::table(), '; ', Base\Plain::table(), '; ', Model::table(), "\n";
echo Base\Plain::both(), "\n";
echo get_class(Admin::create()->copy()), ' ', implode(' ', User::many(2)), ' ', implode(' ', Admin::many(1)), "\n";
var_dump(User::is(new Admin()), Admin::is(new User()), Base\Plain::is(new Base\Plain()));
echo Model::stats(), "\n";

// ── enums ──
echo Level::of(9)->name, Level::of(5)->name, ' ', Level::DEFAULT->up()->name, ' ', count(Level::cases()), "\n";
var_dump(Level::High, Kind::B, Level::from(1) === $b->level, Level::tryFrom(4));
echo match ($k->level) { Level::Low => 'low', Level::High => 'high' }, "\n";
try {
    Level::from(77);
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}

// ── closures both ways ──
$em = new Emitter();
$seen = [];
$em->on('x', function ($p, $q) use (&$seen) { $seen[] = $p . $q; return count($seen); });
echo $em->fire('x', 'a', 'b'), $em->fire('x', 'c', 'd'), ' ', implode(',', $seen), ' ', var_export($em->fire('none'), true), "\n";
$cnt = $em->counter();
echo $cnt(), $cnt(), "\n";
$add = Base\adder(5);
echo $add(1), ' ', implode(',', array_map($add, [1, 2])), ' ', Base\apply($add, 10), "\n";
$dbl = Base\byref();
$v = 21;
echo $dbl($v), $dbl($v), ' ', $v, "\n";
echo Base\applyRef(function (int &$x) { $x = -$x; }, 8), ' ', Base\applyRef($dbl, 8), "\n";
class Calc
{
    public function inc(int $x): int
    {
        return $x + 1;
    }

    public static function dec(int $x): int
    {
        return $x - 1;
    }

    public function __invoke(int $x): string
    {
        return 'invoked ' . $x;
    }
}
echo Base\apply('strrev', 123), Base\apply([new Calc(), 'inc'], 4), Base\apply('Calc::dec', 4), ' ', Base\apply(new Calc(), 4), "\n";
echo implode(',', Base\sorted([3, 1, 2], fn($x, $y) => $y <=> $x)), ' ', implode(',', Base\mapped([1, 2, 3])), "\n";
echo implode(',', array_map('Base\\sorted', [[2, 1]], [fn($x, $y) => $x <=> $y])[0]), "\n";
$bound = Closure::bind(function () { return $this->weight; }, $a, Node::class);
echo $bound(), "\n";

// ── properties and methods only the program has, a value of a class only it knows ──
class Dyn
{
    private array $d = [];

    public function __get(string $n): mixed
    {
        return $this->d[$n] ?? null;
    }

    public function __set(string $n, mixed $v): void
    {
        $this->d[$n] = $v;
    }

    public function __isset(string $n): bool
    {
        return isset($this->d[$n]);
    }
}
class Plain
{
    public int $size = 0;
    public string $gone = 'here';
}
echo Base\prop(new Dyn(), 3), ' ', Base\prop(new Plain(), 4), ' ', Base\prop(new stdClass(), 5), "\n";
var_dump($b, new Sealed('dump'));
print_r($sq);
