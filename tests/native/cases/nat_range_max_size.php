<?php
// range() past php's maximum array size raises its ValueError instead of building the list.
foreach ([[0, PHP_INT_MAX, 1], [0, 8589934592, 4], [10, 0, 3]] as [$a, $b, $s]) {
    try { echo count(range($a, $b, $s)), "\n"; } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
}
try { range(0.0, 1e20, 1.0); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
