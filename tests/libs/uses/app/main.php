<?php

use Base\{Fault, Shape, Side};
use Top\{Box, Report};

final class Cube extends Box
{
    public function size(): int
    {
        return parent::size() * $this->w;
    }
}

final class Loud extends Fault {}

$b = (new Box('box'))->tag('a')->tag('b');
$c = Cube::make('cube');
$r = (new Report())->add($b, $c, Base\Point::make('dot'));
echo $r->lines(), "\n", $r->total(), "\n";
echo $b->chain($c)->name, ' ', $b->next === $c ? 'same' : 'other', ' ', Shape::made(), "\n";
echo Top\guarded(3), ' ', Top\guarded(-1), "\n";
echo Top\side(Side::Left), ' ', Base\total([$b, $c]), "\n";
try {
    Base\check(-5, 'depth');
} catch (Fault $e) {
    echo $e->getMessage(), ' at ', basename($e->getFile()), ':', $e->getLine(), "\n";
}
var_dump($c instanceof Box, $c instanceof Base\Sized, new Loud('x') instanceof Fault, $b);
echo json_encode($b), ' ', count((new ReflectionClass(Box::class))->getProperties()), "\n";
print_r(unserialize(serialize(new Box('s', 4))));
