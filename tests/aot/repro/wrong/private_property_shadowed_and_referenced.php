<?php
// A private array property that its class takes a reference to loses its default value when a subclass declares a property of the same name.
// issue: #1172
// @native
class I { private array $items = [1, 2]; public function put(int $i): void { $this->items[] = $i; $r = &$this->items; $r[] = 1; } public function n(): int { return count($this->items); } }
class J extends I { public array $items = ["a"]; }
$j = new J; $j->put(4); $j->items[] = "c"; echo $j->n(), implode(",", $j->items), "\n";
