<?php
// Property hooks (8.4), union-typed properties, `static` returns, late static binding, interface / abstract constants.
interface HasName { const PREFIX = "n:"; public function name(): string; }
abstract class Base implements HasName {
  const KIND = "base";
  public static function create(): static { return new static(); }
  public function kind(): string { return static::KIND; }
  public function name(): string { return self::PREFIX . static::class; }
  abstract public function v(): int;
}
class A extends Base { const KIND = "a"; public function v(): int { return 1; } }
class B extends Base { const KIND = "b"; public function v(): int { return 2; } }
class U {
  public int|string $id = 0;
  public string $first = "a";
  public string $full { get => $this->first . "!"; }
  private int $n = 0;
  public int $counter { get => $this->n; set(int $v) { $this->n = $v * 2; } }
}
$a = A::create(); $b = B::create();
echo $a->kind(), $b->kind(), " ", $a->name(), " ", $b->v(), "\n";
var_dump($a instanceof HasName, $a instanceof Base, $b instanceof A);
echo HasName::PREFIX, Base::KIND, A::KIND, "\n";
$u = new U();
$u->id = "x7";
echo $u->id, "\n";
$u->id = 42;
echo $u->id + 1, "\n";
echo $u->full, "\n";
$u->counter = 5;
echo $u->counter, "\n";
var_dump($u);
print_r($u);
echo "\n";
function total(Base ...$xs): int { $t = 0; foreach ($xs as $x) { $t += $x->v(); } return $t; }
echo total($a, $b, A::create()), "\n";
for ($i = 0; $i < 3; $i++) { $u->first = "f" . $i; echo $u->full, " "; }
echo "\n";
