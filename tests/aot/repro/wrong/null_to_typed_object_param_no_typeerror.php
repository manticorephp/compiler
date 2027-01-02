<?php
// null returned by a ?S function passes a non-nullable S parameter instead of throwing TypeError
// issue: #1175
class S { public int $n = 1; }
function g(): ?S { return null; }
function rd(S $s): int { echo "in\n"; return $s->n; }
try { echo rd(g()), "\n"; } catch (\Error $e) { echo get_class($e), "\n"; }
