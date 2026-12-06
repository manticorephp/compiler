<?php
// Native: a by-reference foreach over a null ?Manticore\Ds\Map throws the generator by-reference Exception ; a null one is the foreach TypeError.
// @native
use Manticore\Ds\Map;
$m = new Map(); $m->set('a', 1);
try { foreach ($m as &$x) {} } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
unset($x);
function nb(?Map $m): void { foreach ($m as &$x) { echo $x; } echo "walked\n"; }
try { nb(null); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
