<?php
// A function declared `: array` returning a method's Generator is narrowed to the Generator type instead of raising php's TypeError.
// issue: #842
class Gen { public function items(): iterable { yield 1; } }
function asArray(object $o): array { return $o->items(); }
try { asArray(new Gen); echo "no throw\n"; } catch (TypeError $t) { echo $t->getMessage(), "\n"; }
