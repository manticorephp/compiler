<?php
// Virtual dispatch: abstract base, overrides (class-id compare chain), interface receivers,
// union receivers, inherited-but-not-overridden methods (one target: direct call).
interface Shape
{
    public function area(): float;
    public function name(): string;
}

abstract class Base implements Shape
{
    public function __construct(protected string $tag) {}
    abstract public function area(): float;
    public function name(): string { return $this->tag; }
    public function describe(): string { return $this->name() . "=" . $this->area(); }
}

final class Circle extends Base
{
    public function __construct(public float $r) { parent::__construct("circle"); }
    public function area(): float { return 3.0 * $this->r * $this->r; }
}

class Rect extends Base
{
    public function __construct(public float $w, public float $h) { parent::__construct("rect"); }
    public function area(): float { return $this->w * $this->h; }
    public function name(): string { return "rect " . $this->w . "x" . $this->h; }
}

final class Square extends Rect
{
    public function __construct(float $s) { parent::__construct($s, $s); }
    public function name(): string { return "square"; }
}

final class Blob implements Shape
{
    public function area(): float { return 1.0; }
    public function name(): string { return "blob"; }
}

function total(Shape $a, Shape $b, Shape $c): float { return $a->area() + $b->area() + $c->area(); }
function show(Base $b): string { return $b->describe(); }

$c = new Circle(2);
$r = new Rect(2, 3);
$s = new Square(4);
$bl = new Blob();
echo total($c, $r, $s), " ", total($bl, $bl, $c), "\n";
echo show($c), " | ", show($r), " | ", show($s), "\n";
for ($i = 0; $i < 2; $i++) {
    $u = $i === 0 ? $c : $bl;
    echo $u->name(), ":", $u->area(), " ";
}
echo "\n";
$sum = 0.0;
for ($i = 0; $i < 1000; $i++) {
    $sum += total($c, $s, $i % 2 === 0 ? $r : $bl);
}
echo $sum, "\n";
