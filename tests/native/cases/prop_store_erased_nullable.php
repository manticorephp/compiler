<?php
// A wrong-typed store into a ?T property through an erased receiver is checked and coerced as php does.
class TN { public ?int $i = null; public ?float $f = null; public ?bool $b = null; public ?string $s = null; }
function put(mixed $o, string $p, mixed $x): void {
    try {
        switch ($p) {
            case 'i': $o->i = $x; break;
            case 'f': $o->f = $x; break;
            case 'b': $o->b = $x; break;
            case 's': $o->s = $x; break;
        }
        var_dump($o->$p);
    } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
}
$o = new TN;
foreach (['i', 'f', 'b', 's'] as $p) {
    foreach (["abc", "7", 3, null, [1]] as $x) {
        put($o, $p, $x);
    }
}
