<?php
// @native
// `$r[] =` through a reference to a property already written once: the reference's box owned a buffer the statement freed
class I { private array $items = [1, 2]; private array $ks = ['a' => 1];
 public function put(): void { $this->items[] = 7; $r = &$this->items; $r[] = 1; $r[0] = 5; $k = &$this->ks; $this->ks['b'] = 2; $k['c'] = 3; }
 public function m(): string { return json_encode([$this->items, $this->ks]); } }
function mk($q) { $a = []; $a[] = $q; $a[] = "c"; return $a; }
$j = new I; $j->put(); $z = mk("a"); $y = mk("b"); echo $j->m(), count($z), count($y), "\n";
for ($n = 0; $n < 2000; $n++) { $j = new I; $j->put(); } echo $j->m(), "\n";
