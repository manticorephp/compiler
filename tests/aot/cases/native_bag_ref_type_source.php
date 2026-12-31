<?php
// @native
class O { public int $n = 1; public array $xs = [1]; }
$o = new O; $std = new stdClass; $std->x = &$o->n;
try { $std->x = "s"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
$std->x = "7"; var_dump($o->n, $std->x);
$k = 'x'; try { $std->$k = []; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
var_dump($o->n);
$std->xs = &$o->xs; $std->xs[] = 2; echo json_encode($o->xs), "\n";
for ($i = 0; $i < 20000; $i++) { try { $std->x = str_repeat("s", 40); } catch (TypeError $e) { } } echo $o->n, "\n";
// a write that throws half way through a bound property leaves the property its array
$q = new O; $std->y = &$q->xs;
try { $std->y[0]['a'] = 1; } catch (Error $e) { echo $e->getMessage(), "\n"; }
try { $std->y[0][1][2] = 1; } catch (Error $e) { echo $e->getMessage(), "\n"; }
echo json_encode($q->xs), "\n";
