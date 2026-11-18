<?php
// __get / __set / __isset / __unset, __call / __callStatic (front end rewrite), __invoke on an object variable.
class M {
  private array $d = [];
  public function __get(string $n): mixed { echo "get $n\n"; return $this->d[$n] ?? null; }
  public function __set(string $n, mixed $v): void { echo "set $n\n"; $this->d[$n] = $v; }
  public function __isset(string $n): bool { return isset($this->d[$n]); }
  public function __unset(string $n): void { unset($this->d[$n]); }
  public function __call(string $m, array $a): mixed { return $m . count($a); }
  public static function __callStatic(string $m, array $a): mixed { return "s" . $m; }
  public function __invoke(int $x): int { return $x * 2; }
}
$m = new M();
$m->foo = 5;
echo $m->foo, "\n";
var_dump(isset($m->foo), isset($m->bar));
unset($m->foo);
var_dump(isset($m->foo));
echo $m->hello(1, 2), "\n";
echo M::stat(), "\n";
echo $m(21), "\n";
class Lazy
{
    public int $real = 1;
    public function __get(string $n): string { return "v:" . $n; }
}
class Adder
{
    public function __construct(private int $k) {}
    public function __invoke(int $x): int { return $x + $this->k; }
}
function apply(Adder $f, int $v): int { return $f($v); }
$l = new Lazy();
echo $l->real, " ", $l->anything, " ", strlen($l->other), "\n";
var_dump(isset($l->real), isset($l->nope));
$add = new Adder(10);
echo apply($add, 5), " ", $add(1), "\n";
for ($i = 0; $i < 3; $i++) { $m->k = $i; echo $m->k; }
echo "\n";
