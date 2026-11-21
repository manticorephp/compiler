<?php
// Native: a by-reference foreach over a null ?Manticore\Ds\Map throws the generator by-reference Exception instead of walking nothing.
// issue: #794
// @native
use Manticore\Ds\Map;
$m = new Map(); $m->set('a', 1);
try { foreach ($m as &$x) {} } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
unset($x);
function nb(?Map $m): void { foreach ($m as &$x) { echo $x; } echo "null by-ref walks nothing\n"; }
nb(null);
