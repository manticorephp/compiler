<?php
// one array literal passed to a variadic method through an erased receiver stays one argument
class Coll {
    public array $items = [];
    public function push(...$values): static { foreach ($values as $v) { $this->items[] = $v; } return $this; }
    public function only(array ...$rows): int { return count($rows); }
}
class Other {
    public array $q = [];
    public function push(string $queue): static { $this->q[] = $queue; return $this; }
}
class Solo { public function take(...$v): int { return count($v); } }
class Inv { public function __invoke(...$v): string { return json_encode($v); } }
interface Sink { public function put(...$v): string; }
class S1 implements Sink { public function put(...$v): string { return json_encode($v); } }
function push(mixed $c) { return $c->push(['k' => 'v', 'z' => 1]); }
function two(mixed $c) { return $c->push([1, 2], [3]); }
function none(mixed $c) { return $c->push([]); }
function only(mixed $c): int { return $c->only([1, 2]); }
function take(mixed $c): int { return $c->take([1, 2, 3]); }
function call(Inv $i): string { return $i([1, 2]); }
function put(Sink $s): string { return $s->put([1, 2]); }
echo json_encode(push(new Coll)->items), "\n";
echo json_encode(two(new Coll)->items), "\n";
echo json_encode(none(new Coll)->items), "\n";
echo json_encode((new Other)->push('a')->q), "\n";
echo only(new Coll), take(new Solo), "\n";
echo call(new Inv), put(new S1), "\n";
