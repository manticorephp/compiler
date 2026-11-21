<?php
// Native: `$o->$m($x, $arr)` of a method taking a typed-element array by reference raises "Call to undefined method"
// issue: #802
// @native
final class D {
    /** @param array<int, array<int, mixed>> $out */
    public function names(string $s, array &$out): int { $out[] = [$s, strlen($s)]; return count($out); }
}
$d = new D(); $m = 'names'; $acc = [];
echo $d->$m('ab', $acc), $d->$m('cde', $acc), "\n";
echo count($acc), $acc[1][0], "\n";
