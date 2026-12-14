<?php
// isset over three levels whose middle key is itself an element read, outer key absent, with an ArrayAccess class in the program
class Bag implements ArrayAccess {
    private array $d = [];
    public function offsetExists(mixed $o): bool { return isset($this->d[$o]); }
    public function offsetGet(mixed $o): mixed { return $this->d[$o]; }
    public function offsetSet(mixed $o, mixed $v): void { $this->d[$o] = $v; }
    public function offsetUnset(mixed $o): void { unset($this->d[$o]); }
}
function mk(string $k): array { return json_decode($k, true); }
function t(array $hints, string $field): void {
    echo (int)isset($hints['fetched'][$hints['fetchAlias']][$field]), "\n";
    echo (int)isset($hints['fetchAlias'], $hints['fetched'][$hints['fetchAlias']][$field]), "\n";
}
t(mk('{"deferEagerLoad":true,"fetchAlias":"p"}'), 'author');
t(mk('{"fetchAlias":"p","fetched":{"p":{"author":1}}}'), 'author');
t(mk('{"fetchAlias":"p","fetched":{"q":{"author":1}}}'), 'author');
