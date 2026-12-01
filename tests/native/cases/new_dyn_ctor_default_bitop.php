<?php
// `new $cls()` of a class whose constructor default is a constant expression (`C::A | C::B`, MultipleIterator's)
class Flags {
    public const A = 1;
    public const B = 4;
    public function __construct(public int $f = Flags::A | Flags::B, public string $s = 'x' . 'y', public int $n = -(2 * 3)) {}
}
class P { public $a; }
function mk(string $cls, array $args): object { return \count($args) > 0 ? new $cls(...$args) : new $cls(); }
var_dump(mk('MultipleIterator', [])->getFlags(), mk('MultipleIterator', [MultipleIterator::MIT_KEYS_ASSOC])->getFlags());
$f = mk('Flags', []);
var_dump($f->f, $f->s, $f->n, get_class(mk('P', [])));
$pdo = new PDO('sqlite::memory:');
var_dump($pdo->query("select 1 as a")->fetchObject('P')->a);
