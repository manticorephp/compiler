<?php
final class Cd {
    /** @var array<string, bool> */
    public array $maybe = [];
    public function __construct(public string $parent = '') {}
}
/** @param array<string, Cd> $classes */
function grant(array $classes, string $cur, string $pn): void {
    while ($cur !== '') { $classes[$cur]->maybe[$pn] = true; $cur = $classes[$cur]->parent; }
}
$cs = ['A' => new Cd(), 'B' => new Cd('A')];
grant($cs, 'B', 'x');
grant($cs, 'A', 'y');
echo \implode(',', \array_keys($cs['A']->maybe)), ' ', \implode(',', \array_keys($cs['B']->maybe)), "\n";
