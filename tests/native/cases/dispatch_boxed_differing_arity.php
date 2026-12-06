<?php
// one `get` call over targets answering different classes AND taking different parameter lists
interface Locator { public function get(string $id): ?object; }
class Rich implements Locator { public function get(string $id, int $mode = 1): ?object { return $mode ? new ArrayObject([$id]) : null; } }
class Plain implements Locator { public function get(string $id): ?object { return new SplStack(); } }
function look(Locator $l, string $id): string { $o = $l->get($id); return $o === null ? 'null' : get_class($o); }
echo look(new Rich(), 'a'), ' ', look(new Plain(), 'b'), "\n";
