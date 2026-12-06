<?php
// a method call on a cell receiver whose candidates include a static method with array / constant-expression defaults
class Req { public static function create(string $uri, string $method = 'GET', array $parameters = [], array $server = [], int $f = 1 | 4): string
    { return $uri . ' ' . $method . ' ' . count($parameters) . count($server) . $f; } }
class Factory { public function create(string $type, mixed $data = null, array $options = []): string { return 'form ' . $type . count($options); } }
function mk(int $i): mixed { return $i === 0 ? new Factory : new Req; }
echo mk(0)->create('t', null, ['a' => 1]), "\n", mk(1)->create('/u', 'POST', ['p' => 1]), "\n", mk(1)->create('/v'), "\n";
