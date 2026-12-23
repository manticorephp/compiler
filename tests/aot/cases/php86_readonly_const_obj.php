<?php
// readonly property defaults, and writes to an object held by a constant
final readonly class R { public int $a = 5; public array $b = [1];
  public function __construct() { try { $this->a = 6; } catch (Error $e) { echo $e->getMessage(), "\n"; } } }
$r = new R; var_dump($r);
class O { public int $n = 1; public ?array $a = ['k' => 1]; }
const C = new O;
class K { const D = C; }
C->n += 2; C->n++; C->a['z'] = 3; echo C->n, " ", json_encode(C->a), "\n";
var_dump(isset(C->n), isset(C->nope)); unset(C->a['k']); echo json_encode(C->a), "\n";
