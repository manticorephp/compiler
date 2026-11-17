<?php
// Inheritance: parent properties and methods, parent::__construct, overrides, parent:: calls,
// late static binding (static:: constants, new static, static methods) resolved per class.
class Animal
{
    const SOUND = "...";
    protected int $legs = 4;
    public function __construct(public string $name, protected float $weight = 1.5) {}
    public function speak(): string { return $this->name . " says " . static::SOUND; }
    public function legs(): int { return $this->legs; }
    public function heavier(float $by): float { $this->weight += $by; return $this->weight; }
    public static function create(string $n): static { return new static($n); }
    public function kind(): string { return "animal"; }
}

class Dog extends Animal
{
    const SOUND = "woof";
    public int $tricks = 0;
    public function __construct(string $name, public string $breed = "mutt")
    {
        parent::__construct($name, 20.0);
        $this->tricks = 2;
    }
    public function kind(): string { return "dog/" . parent::kind(); }
    public function learn(): int { return ++$this->tricks; }
}

class Bird extends Animal
{
    const SOUND = "tweet";
    public function __construct(string $name)
    {
        parent::__construct($name);
        $this->legs = 2;
    }
}

$d = new Dog("rex", "lab");
echo $d->speak(), " ", $d->legs(), " ", $d->kind(), " ", $d->breed, " ", $d->tricks, "\n";
echo $d->learn(), " ", $d->heavier(0.5), "\n";
$b = new Bird("tweety");
echo $b->speak(), " ", $b->legs(), " ", $b->kind(), " ", $b->heavier(1.0), "\n";
$a = new Animal("generic");
echo $a->speak(), " ", $a->legs(), " ", $a->kind(), "\n";
$c = Bird::create("polly");
echo $c->speak(), " ", $c->legs(), "\n";
$x = Animal::create("thing");
echo $x->speak(), " ", $x->name, "\n";
