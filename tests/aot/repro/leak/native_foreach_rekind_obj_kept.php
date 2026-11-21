<?php
// Native backend: a foreach variable rebound from strings to objects keeps its last object alive past the function.
// issue: #782
// @native
final class O { public function __construct(public int $i) {} public function __destruct() { echo "d{$this->i}\n"; } }
/** @param O[] $objs */
function md(array $objs): void { foreach (['x'] as $v) {} foreach ($objs as $v) {} echo get_class($v), "\n"; }
md([new O(7)]);
echo "after\n";
