<?php
// `$this->d[$k] ?? null` over a bare-array property that holds a typed (raw-word) buffer.
class Bag implements ArrayAccess {
    public function __construct(private array $d) {}
    public function offsetGet(mixed $o): mixed { return $this->d[$o] ?? null; }
    public function offsetExists(mixed $o): bool { return isset($this->d[$o]); }
    public function offsetSet(mixed $o, mixed $v): void { $this->d[$o] = $v; }
    public function offsetUnset(mixed $o): void { unset($this->d[$o]); }
}
function byLit(mixed $x): mixed { return $x['name']; }
var_dump(byLit(new Bag(['name' => 'bob'])), byLit(new Bag(['name' => 1.5])), byLit(new Bag(['n' => 1])));
