<?php
// Fixes found by the M5 tally: object elements in array compare, closures compared, JsonSerializable, value names.
final class A { public function __construct(public int $v) {} }
final class Money implements JsonSerializable
{
    public function __construct(private int $cents) {}
    public function jsonSerialize(): mixed { return ['amount' => $this->cents / 100]; }
}
final class Id implements JsonSerializable { public function jsonSerialize(): mixed { return 42; } }
final class Box { public function get(): int { return 1; } }
function use_box(Box $b): int { return $b->get(); }
function pick(int $i): mixed { return $i > 0 ? new Box() : false; }

$f = function () {};
var_dump([$f] == [$f], [$f] === [fn() => 1], [new A(1)] == [new A(1)], [new A(1)] === [new A(1)], [new A(1)] == [new A(2)]);
echo json_encode(['m' => new Money(1250), 'i' => [new Id()]]), "\n";
echo count((array) new RuntimeException("x")), "\n";
try { use_box(pick(0)); } catch (TypeError $e) { echo explode(", called in", $e->getMessage())[0], "\n"; }
try { $b = pick(0); $b->get(); } catch (Error $e) { echo $e->getMessage(), "\n"; }
