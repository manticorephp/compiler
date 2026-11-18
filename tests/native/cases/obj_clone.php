<?php
// clone: shallow copy with counts taken, arrays copy-on-write, __clone on the copy, subclass through a base type.
class Inner
{
    public int $v = 1;
}

class Bag
{
    public string $name;
    public array $items = [1, 2];
    public Inner $inner;
    public $any = "loose";
    public ?Bag $peer = null;
    public static int $clones = 0;

    public function __construct(string $n)
    {
        $this->name = $n . "!";
        $this->inner = new Inner();
    }

    public function __clone()
    {
        self::$clones++;
        $this->name = $this->name . "(copy)";
    }
}

class Deep extends Bag
{
    public float $f = 1.5;

    public function __clone()
    {
        parent::__clone();
        $this->inner = clone $this->inner;
    }
}

class Plain
{
    public function __construct(public int $a, public string $s) {}
    public function __destruct() { echo "bye ", $this->a, "\n"; }
}

$a = new Bag("a");
$b = clone $a;
$b->items[] = 3;
$b->inner->v = 9;
echo $a->name, " ", $b->name, " ", \count($a->items), " ", \count($b->items), " ", $a->inner->v, "\n";
var_dump($a === $b, $a->inner === $b->inner);

function copyOf(Bag $x): Bag
{
    return clone $x;
}

$d = new Deep("d");
$e = copyOf($d);
$e->inner->v = 5;

echo $e->name, " ", $d->inner->v, " ", $e->inner->v, " ", Bag::$clones, "\n";
var_dump($e);
var_dump($e instanceof Deep);
$p = new Plain(1, "x");
$q = clone $p;
$q->a = 2;
unset($p);
echo "mid\n";
$q = null;
var_dump(clone new Inner());
echo "end\n";
