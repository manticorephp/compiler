<?php
// unserialize() calls __wakeup() on every restored object, innermost first.
class W {
    public ?W $c = null;
    public string $n = '';
    public function __wakeup(): void { echo "wakeup ", $this->n, "\n"; }
}
class V extends W {}
$a = new W(); $a->n = 'outer';
$b = new V(); $b->n = 'inner';
$a->c = $b;
$s = serialize([$a, new W()]);
echo "go\n";
$r = unserialize($s);
echo "done ", $r[0]->c->n, "\n";
