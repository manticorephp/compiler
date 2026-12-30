<?php
// A private array property that its class takes a reference to loses its default value when a subclass declares a property of the same name.
// @native
class I { private array $items = [1, 2]; public function put(int $i): void { $this->items[] = $i; $r = &$this->items; $r[] = 1; } public function n(): int { return count($this->items); } }
class J extends I { public array $items = ["a"]; }
$j = new J; $j->put(4); $j->items[] = "c"; echo $j->n(), implode(",", $j->items), "\n";
// a slot a subclass declares again is one slot: a reference taken through either class retypes both
class P { public int $p = 1; private ?string $s = 'x'; public function g(): int { return $this->p; } public function s(): ?string { return $this->s; } public function un(): void { unset($this->s); } }
class Q extends P { public int $p = 2; public string $s = 'q'; }
$q = new Q; $r = &$q->p; $r = 5; echo $q->g(), (new P)->g(), $q->s(), $q->s, "\n";
$q->un(); try { echo $q->s(); } catch (Error $e) { echo $e->getMessage(), "\n"; } echo $q->s, "\n";
