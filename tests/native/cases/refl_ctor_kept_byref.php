<?php
// A reflection trampoline hands an element of its argument array to a constructor parameter the body keeps by reference: bound as a temporary (php: "must be passed by reference, value given").
class Sec {
    public array $own;
    public function __construct(public string $name, array &$sections) { array_unshift($sections, $this); $this->own = &$sections; }
}
$r = (new ReflectionClass(Sec::class))->newInstanceArgs(['b', []]);
echo $r->name, ' ', count($r->own), "\n";
