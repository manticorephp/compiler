<?php
// A cell-receiver dispatch arm whose by-ref param takes another class than the argument raises php's TypeError there (symfony ArrayIterator::asort beside Collator::asort).
final class Bag { private array $s = ['b' => 2, 'a' => 1]; public function asort(int $flags = \SORT_REGULAR): bool { asort($this->s, $flags); return true; } public function keys(): string { return implode(',', array_keys($this->s)); } }
final class Coll { public function asort(array &$array, int $flags = 0): bool { asort($array, $flags); return true; } }
function sortIt(mixed $o, int $flags): string { $o->asort($flags); return $o instanceof Bag ? $o->keys() : '?'; }
$c = new Coll(); $arr = [3, 1]; $c->asort($arr);
echo sortIt(new Bag(), \SORT_STRING), ' ', implode(',', $arr), "\n";
try { sortIt($c, 0); } catch (\TypeError $e) { echo get_class($e), "\n"; }
