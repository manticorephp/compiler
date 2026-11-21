<?php
// Native: foreach over a null ?IteratorAggregate parameter raises "Error: null" instead of walking nothing.
// issue: #801
// @native
function walk(?IteratorAggregate $it): void { foreach ($it as $v) { echo $v; } echo "walked\n"; }
walk(null);
walk(new ArrayObject([1, 2]));
