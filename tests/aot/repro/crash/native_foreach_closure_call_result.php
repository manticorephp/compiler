<?php
// native: foreach over the result of a callable parameter's call is refused ("unsupported foreach : cell") when one closure answers an aggregate and another an array.
// issue: #887
// @native
class AgGen implements IteratorAggregate { public function getIterator(): Generator { yield 'a' => 1; } }
function first(callable $f): string { foreach ($f() as $k => $v) { return "$k=$v"; } return 'none'; }
echo first(fn() => new AgGen), "\n", first(fn() => [9 => 'z']), "\n";
