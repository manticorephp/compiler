<?php
class V implements IteratorAggregate, ArrayAccess {
    public array $vars = ['p' => ['a', 'b', 'c']];
    public array $kids = [];
    public function getIterator(): Traversable { return new ArrayIterator($this->kids); }
    public function offsetExists(mixed $o): bool { return isset($this->kids[$o]); }
    public function offsetGet(mixed $o): mixed { return $this->kids[$o]; }
    public function offsetSet(mixed $o, mixed $v): void { $this->kids[$o] = $v; }
    public function offsetUnset(mixed $o): void { unset($this->kids[$o]); }
}
function f(V $view) {
    foreach ($view as $e) {
        array_splice($e->vars['p'], -2, 0, 'ins');
    }
}
$a = new V; $a['x'] = new V; $a['y'] = new V;
f($a);
echo json_encode($a['y']->vars), "\n";
