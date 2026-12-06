<?php
// foreach over a null ?IteratorAggregate parameter is php's warning text as a TypeError (user decision 2026-11-29;
// a difftest known divergence: php warns and skips the loop); an object walks.
function walk(?IteratorAggregate $it): void { foreach ($it as $v) { echo $v; } echo "walked\n"; }
try { walk(null); } catch (TypeError $t) { echo $t->getMessage(), "\n"; }
walk(new ArrayObject([1, 2]));
