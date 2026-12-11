<?php
// A `return $this->buf[$k]` over a user ArrayAccess object hands the caller a count of its own (array and mixed returns).
final class Ring implements ArrayAccess {
    private array $values = [];
    public function offsetExists(mixed $key): bool { return isset($this->values[$key]); }
    public function offsetGet(mixed $key): mixed { return $this->values[$key]; }
    public function offsetSet(mixed $key, mixed $value): void { $this->values[$key] = $value; }
    public function offsetUnset(mixed $key): void {}
}
final class Box { public function __construct(public string $n) {} }
final class Buf {
    private Ring $buf;
    public function __construct() { $this->buf = new Ring(); }
    public function seed(string $l): void { $this->buf[$l] = ['Names' => [$l => 1], 'E' => ['a']]; $this->buf['s'] = str_repeat($l, 3); $this->buf['o'] = new Box($l); }
    public function arr(string $l): array { return $this->buf[$l]; }
    public function str(string $l): string { return $this->buf[$l]; }
    public function obj(string $l): Box { return $this->buf[$l]; }
    public function any(string $l): mixed { return $this->buf[$l]; }
    public function anyNarrow(string $l): int|string|array|Box { return $this->buf[$l]; }
}
$b = new Buf(); $b->seed('m');
foreach (['arr' => 'm', 'str' => 's', 'obj' => 'o', 'any' => 'm', 'anyNarrow' => 'm'] as $f => $k) {
    for ($i = 0; $i < 4; $i++) {
        $d = $b->$f($k);
        $junk = ['p' => 1, 'q' => [], 'z' => 2, 'y' => str_repeat('x', 3)];
        echo $f, $i, ' ', is_array($d) ? implode(',', array_keys($d)) : (is_object($d) ? $d->n : $d), "\n";
    }
}
