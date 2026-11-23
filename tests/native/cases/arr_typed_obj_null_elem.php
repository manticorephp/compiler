<?php
// a cell list holding a null stored into a `?C` list slot (`array<string, array<int, ?C>>`): the conversion to the object buffer keeps the null, no TypeError
final class Nd { public function __construct(public int $v) {} }
final class P { public function __construct(public ?Nd $default) {} }
final class Q { public function __construct(public ?Nd $default) {} }
final class Sigs {
    /** @var array<string, array<int, ?Nd>> */
    public array $defs = [];
}
function fill(Sigs $s, string $name, array $params): void
{
    $pdefs = [];
    foreach ($params as $p) {
        $pdefs[] = $p->default;
    }
    $s->defs[$name] = $pdefs;
}
$s = new Sigs();
fill($s, 'f', [new P(null), new Q(new Nd(3)), 5 > 3 ? new P(null) : 7]);
fill($s, 'g', [new P(new Nd(4))]);
foreach ($s->defs as $n => $ds) { foreach ($ds as $i => $d) { echo $n, $i, ' ', $d === null ? 'null' : $d->v, "\n"; } }
