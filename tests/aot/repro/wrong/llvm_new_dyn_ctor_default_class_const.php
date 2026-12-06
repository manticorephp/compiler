<?php
// LLVM: new $cls() of a user class whose constructor default names a class constant raises Undefined constant.
// issue: #863
class Flags {
    public const A = 1;
    public const B = 4;
    public function __construct(public int $f = Flags::A | Flags::B, public string $s = 'x' . 'y', public int $n = -(2 * 3)) {}
}
class P { public $a; }
class Sur { public function __construct(public array $types = ['text/html', 'text/xml'], public array $m = ['a' => 1 << 2]) {} }
function mk(string $cls, array $args): object { return \count($args) > 0 ? new $cls(...$args) : new $cls(); }
var_dump(mk('MultipleIterator', [])->getFlags(), mk('MultipleIterator', [MultipleIterator::MIT_KEYS_ASSOC])->getFlags());
$f = mk('Flags', []);
var_dump($f->f, $f->s, $f->n, get_class(mk('P', [])));
$pdo = new PDO('sqlite::memory:');
var_dump($pdo->query("select 1 as a")->fetchObject('P')->a);
$s = mk('Sur', []);
var_dump($s->types, $s->m);
$n = 0;
for ($i = 0; $i < 30000; $i++) { $n += \count(mk('Sur', [])->types); }
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 30000; $i++) { $n += \count(mk('Sur', [])->types); }
echo $n, ' ', memory_get_peak_usage() - $m0 < 200000 ? 'flat' : 'grows', "\n";
