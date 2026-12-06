<?php
// LLVM: the value of `$this->cache[$k] = [[...]]` (a list-of-shapes docblock property) reads back as an empty array.
// issue: #851
class C {
    /** @var array<string, list<array{0: string, 1: bool, 2: bool}>|null> */
    private array $cache = [];
    public function read(string $path): ?array
    {
        if ($path === 'none') { return $this->cache[$path] = null; }
        return $this->cache[$path] = [['x', true, false]];
    }
}
$c = new C();
var_dump($c->read('a'));
