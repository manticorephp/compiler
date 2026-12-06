<?php
enum Dir: string { case Asc = 'ASC'; case Desc = 'DESC'; }
final class Crit { public function __construct(private array $o) {} public function orderings(): array { return $this->o; } }
function sql(array $by): string { return implode(',', array_map(static fn (Dir $d): string => $d->value, $by)); }
function load(Crit $c): string {
    $order = array_map(static fn (Dir $d): string => $d->value, $c->orderings());
    return implode(',', $order) . '|' . sql($c->orderings());
}
echo load(new Crit(['a' => Dir::Asc, 'b' => Dir::Desc])), "\n";
