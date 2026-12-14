<?php
// An enum-array property shows its cases, not their ordinals, in (array), get_object_vars, foreach and serialize().
enum S { case A; case B; }
final class Q {
    /** @param S[] $e */
    public function __construct(public array $e = []) {}
}
$q = new Q([S::B, S::A]);
var_dump((array)$q);
var_dump(get_object_vars($q));
foreach ($q as $k => $v) { var_dump($v); }
echo serialize($q), "\n";
