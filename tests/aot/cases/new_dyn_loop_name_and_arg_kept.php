<?php
// `new $c($arg)` and `$o->{$expr}()` in a loop: a name and an argument built per iteration outlive it (the resolver's memo, the constructor's property)
class K0 { public function __construct(public string $tag) {} }
class K1 { public function __construct(public string $tag) {} }
class K2 { public function __construct(public string $tag) {} }
$keep = [];
for ($i = 2; $i >= 0; $i--) {
    $keep[] = new ("K$i")("t$i");
}
for ($i = 0; $i < 3; $i++) {
    $o = new ("K$i")("u$i");
    echo get_class($o), ' ', $o->tag, "\n";
}
foreach ($keep as $o) {
    echo get_class($o), ' ', $o->tag, "\n";
}
class M { public array $log = []; public function setA(int $v): static { $this->log[] = "a$v"; return $this; } public function setB(int $v): static { $this->log[] = "b$v"; return $this; } }
$m = new M;
foreach (['B', 'A', 'B'] as $i => $k) { $m->{'set' . $k}($i); }
echo implode(',', $m->log), "\n";
