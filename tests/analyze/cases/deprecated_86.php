<?php

use Lib\Thing as let;
use function Lib\helper as is;
use const Lib\VALUE as _;
use Lib\Other\_;

function f(): int { try { return 1; } finally { return 2; } }
function g(): void { try {} finally { if (rand()) { return; } $h = function () { return 1; }; } }
$c = function () { try {} finally { return; } };

class Ctor
{
    public function __construct() { if (rand()) { return null; } }
    public function __destruct() { return 1; }
}

class Gen
{
    public function __construct() { yield 1; }
    public function __destruct() { yield from []; }
}

class Fine
{
    public function __construct() { $f = function () { return 1; }; return; }
    public function __debugInfo(): array { return []; }
    public function readonly() {}
    public function let() {}
    const is = 1;
}

class Dbg { public function __debugInfo(): ?array { return null; } }
class Dbg2 { public function __debugInfo(): array|null { return []; } }

class Consts { const namespace = 1; }
interface IConsts { const namespace = 1; }
enum EConsts { case namespace; }

function readonly(): void {}
function let(): void {}

const is = 1;
define('let', 2);
define('_', 3);
define('OK', 4, false);

class_alias('Fine', 'is');

var_dump(is_double(1.0), is_long(1), is_integer(1), doubleval('1'), strcoll('a', 'b'), metaphone('abc'));
var_dump(spl_object_hash(new Fine()), spl_classes());
$a = [1];
sort($a, SORT_LOCALE_STRING);

var_dump(is_a('Fine', 'Fine'), is_a('Fine', 'Fine', false), is_subclass_of('Fine', 'Fine', false));
var_dump(is_a(new Fine(), 'Fine'), is_a('Fine', 'Fine', true), is_subclass_of('Fine', 'Fine'));

$o = new Fine();
array_walk($o, fn($v) => 1);
array_walk_recursive($o, fn($v) => 1);
array_walk($a, fn($v) => 1);
http_build_query($o);
http_build_query([$o]);
http_build_query($a);

class Own extends ArrayIterator { public function asort(int $flags = 0): true { return true; } }
$own = new Own([1]);
$own->asort();
$own->ksort();
$it = new RecursiveArrayIterator([1]);
$it->asort(); $it->natsort(); $it->natcasesort(); $it->getFlags(); $it->setFlags(0);
$it->uasort(fn($x, $y) => 0); $it->uksort(fn($x, $y) => 0);
$it->getArrayCopy();
$ao = new ArrayObject([1]);
$ao->asort();

$file = new SplTempFileObject();
$file->fputcsv(['a'], escape: '');
$file->fgetcsv(escape: '');
$file->setCsvControl(escape: '');
$file->getCsvControl();

class Refl { public static $s = 1; public $i = 1; public static function st() {} public function m() {} }
class NotRefl {}
(new ReflectionMethod(Refl::class, 'st'))->invoke(new Refl);
(new ReflectionMethod('Refl', 'st'))->invokeArgs(new NotRefl, []);
(new ReflectionMethod('Refl', 'st'))->invoke(null);
(new ReflectionMethod('Refl', 'm'))->invoke(new Refl);
(new ReflectionProperty('Refl', 's'))->setValue('x', 5);
(new ReflectionProperty('Refl', 's'))->setValue(null, 5);
(new ReflectionProperty('Refl', 'i'))->setValue(new NotRefl, 5);
(new ReflectionProperty('Refl', 'i'))->setRawValue(new NotRefl, 5);
(new ReflectionProperty('Refl', 'i'))->setValue(new Refl, 5);
