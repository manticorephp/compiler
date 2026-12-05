<?php
abstract class P { public function imp(mixed $r, ?string $t = null, bool $i = false): mixed { return "P:$r:$t:" . var_export($i, true); } }
class C extends P {
    public function imp(mixed $r, ?string $t = null, bool $i = false, ?string $s = null): mixed {
        $args = \func_get_args();
        if ($s === null) { unset($args[3]); }
        return parent::imp(...$args);
    }
}
$c = new C;
echo $c->imp('a'), "\n", $c->imp('b', 't', true), "\n", $c->imp('c', null, false, 's'), "\n";
