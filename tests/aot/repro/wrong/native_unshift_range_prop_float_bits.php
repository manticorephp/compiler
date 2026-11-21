<?php
// Native: array_unshift onto a doc-typed list<int> property built from range() reads an element back as float bits.
// issue: #791
// @native
final class Q {
    /** @var list<int> */ public array $j;
    /** @param list<int> $j */
    public function __construct(array $j) { $this->j = $j; }
}
$q = new Q(range(1, 4));
array_unshift($q->j, 0);
var_dump($q->j[0] + $q->j[1]);
