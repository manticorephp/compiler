<?php
// clone of an interface-typed value whose classes do and do not declare __clone runs each class's own (symfony ConsoleOutput).
interface Fmt { public function name(): string; }
class Plain implements Fmt { public array $styles = ['a']; public function add(string $s): void { $this->styles[] = $s; } public function name(): string { return 'plain'; } }
class Deep implements Fmt {
    public object $inner;
    public function __construct() { $this->inner = new \stdClass(); $this->inner->v = 1; }
    public function __clone() { $this->inner = clone $this->inner; }
    public function name(): string { return 'deep'; }
}
function dup(?Fmt $f): ?Fmt { return $f ? clone $f : null; }
$p = new Plain(); $q = dup($p); $q->add('b');
echo count($p->styles), count($q instanceof Plain ? $q->styles : []), ' ', $q->name(), "\n";
$d = new Deep(); $e = dup($d); $e->inner->v = 2;
echo $d->inner->v, $e->inner->v, ' ', $e->name(), "\n";
var_dump(dup(null));
