<?php
// An element assignment of null used as a value (`return $this->cache[$k] = null;`) stores, then answers null.
class C {
    /** @var array<string, list<array{0: string, 1: bool, 2: bool}>|null> */
    private array $cache = [];
    public function read(string $path): ?array
    {
        if (\array_key_exists($path, $this->cache)) { return $this->cache[$path]; }
        if ($path === 'none') { return $this->cache[$path] = null; }
        $this->cache[$path] = [['x', true, false]];
        return $this->cache[$path];
    }
}
$c = new C();
var_dump($c->read('none'), $c->read('a'), $c->read('none'));
