<?php
// A lazy ghost whose initializer throws keeps what the initializer wrote and is not started again by a read; php reverts the object to its lazy state.
// issue: #1176
class G { public int $n = 1; public int $m = 2; }
$k = 0;
$g = (new ReflectionClass(G::class))->newLazyGhost(function (G $o) use (&$k) { echo 'run '; if (!$k++) { $o->n = 9; throw new Exception('t'); } });
try { echo $g->m; } catch (Exception $e) { echo $e->getMessage(), "\n"; }
echo $g->m, $g->n, "\n";
