<?php
// `return $this->cache[$k] = null;` out of a ?T method: the store, then null in the return class
class T { public function __construct(public string $id) {} public static function create(string $id): ?T { return $id === 'none' ? null : new T($id); } }
class S {
    /** @var array<string, T|null> */
    private array $tr = [];
    public function make(string $l): ?T {
        if (\array_key_exists($l, $this->tr)) { return $this->tr[$l]; }
        if ($l === 'x') { return $this->tr[$l] = null; }
        if ($l === 'd') { $t = T::create('d'); }
        return $this->tr[$l] = $this->tr['p'] = $t ?? null;
    }
}
$s = new S;
var_dump($s->make('x'), $s->make('d'), $s->make('e'), $s->make('x'), $s->make('p'));
