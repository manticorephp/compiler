<?php
// LLVM: ReflectionClass::newInstanceArgs into a constructor that keeps a by-ref array param reads the bound array as garbage.
// issue: #849
class Sec {
    public array $own;
    public function __construct(public string $name, array &$sections) { array_unshift($sections, $this); $this->own = &$sections; }
}
$r = (new ReflectionClass(Sec::class))->newInstanceArgs(['b', []]);
echo $r->name, ' ', count($r->own), "\n";
