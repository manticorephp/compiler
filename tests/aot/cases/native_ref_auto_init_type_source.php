<?php
// @native
class O { public ?int $n = null; public ?array $a = null; }
$o = new O;
try { $a['k'] = &$o->n; $a['k'][] = 1; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { $a['k']['x']['y'] = 1; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { $r = &$o->n; $r[] = 1; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { $s = new stdClass; $s->p = &$o->n; $s->p[] = 1; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
$a['k'] = &$o->a; $a['k'][] = 1; $a['k'][] = 2;
echo json_encode($o), "\n";
