<?php
// a cell receiver dispatching to an untyped variadic method (`exists($key, ...$other)`) packs a cell argument
final class Proxy { public function exists($key, ...$other_keys): bool|int { echo $key, ':', implode(',', $other_keys), "\n"; return 1; } }
final class Res { public function exists(): bool { return false; } }
final class Ad {
    public function __construct(private mixed $connection) {}
    public function doHave(mixed $id): mixed { return $this->connection->exists($id, $id); }
}
(new Proxy())->exists('a', 'b', 'c');
var_dump((new Ad(new Proxy()))->doHave('k1'), (new Ad(new Res()))->doHave(7));
