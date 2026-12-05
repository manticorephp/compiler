<?php
// An SplFixedArray element read into a local dies with its last holder: the offsetGet result is a statement temporary (stdlib.md §22).
$f = new SplFixedArray(1);
$f[0] = new class { public function __destruct() { echo "freed\n"; } };
$v = $f[0];
$f[0] = null;
unset($v);
echo "after\n";
