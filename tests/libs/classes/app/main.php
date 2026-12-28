<?php

use Acme\Boxed;
use Acme\Circle;
use Acme\Color;
use Acme\Point;
use Acme\Shape;

$p = new Point(2, 3);
echo $p->sum(), "\n";
echo $p->label(), "\n";
echo Point::NAME, ' ', Point::LABEL, "\n";
echo Point::ORIGIN[0], Point::ORIGIN[1], "\n";

$q = new Point(10, 20);
echo $q->sum(), ' ', Point::made(), ' ', Point::$count, "\n";

$c = new Circle(4);
echo $c->name(), ' ', $c->area(), "\n";
var_dump($c instanceof Shape);
echo Shape::SIDES_UNKNOWN, "\n";

$b = new Boxed();
echo $b->grow(5), ' ', $b->unit(), "\n";
var_dump($b instanceof Acme\Sized);

echo Color::Red->value, ' ', Color::Green->loud(), "\n";
echo Color::from('red')->name, "\n";

echo ACME_VERSION, ' ', ACME_LIMIT, "\n";

// Object services over an IMPORTED receiver. These work because the importing
// module holds the imported ClassDef in its own class table, so the generated
// `__mir_dump_object` / `get_object_vars` arms cover it.
//
// `json_encode($p)` is deliberately NOT here: it encodes through
// `__mc_json_enc`, which lives in `manticore_stdlib.o` — a separate module whose
// class table is empty — so it answers `{}` for EVERY object, imported or local.
// That gap predates this feature (see docs/ROADMAP.md); testing it here would
// make this gate red for something it does not measure.
echo get_class($p), ' ', get_class($c), "\n";
var_dump($p);
var_dump($b);
print_r(get_object_vars($p));
echo "\n";

// Static cells: the library owns them, the application reads and writes their representation.
Acme\Registry::touch('x');
echo Acme\Registry::$hits, ' ', Acme\Registry::$tag, ' ', Acme\Registry::$ratio, ' ';
var_dump(Acme\Registry::$on, Acme\Registry::$maybe, Acme\Registry::$loose, isset(Acme\Registry::$unset));
Acme\Registry::$hits = 20;
Acme\Registry::$unset = 4;
Acme\Registry::touch('y');
echo Acme\Registry::$hits, ' ', Acme\SubRegistry::$hits, ' ', Acme\Registry::$unset, "\n";
echo implode(',', Acme\Registry::$names), "\n";

// A normal property beside a promoted one.
$m = new Acme\Mixed_(7);
echo $m->dump(), ' ', $m->first, $m->second, $m->third, $m->fourth, $m->fifth, "\n";

// Property defaults, on the library class and on subclasses declared here.
class AppDefaults extends Acme\Defaults
{
    public int $own = 1;
}

class AppMore extends Acme\MoreDefaults
{
    public $untyped = 'mine';
}

class AppMixed extends Acme\Mixed_
{
}

$d = new Acme\Defaults();
echo $d->show(), "\n";
$a = new AppDefaults();
echo $a->show(), ' ', $a->own, ' ', $a->n, ' ', $a->s, "\n";
$am = new AppMore();
echo $am->show(), ' ', $am->more, "\n";
echo (new AppMixed())->dump(), "\n";

// A redeclaration without a default wins over the library's default.
class AppBare extends Acme\Defaults
{
    public $untyped;
}
var_dump((new AppBare())->untyped);
