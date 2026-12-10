<?php
// A `mixed[][]` docblock on a constructor parameter handed an erased array turns its string keys into raw pointers.
// issue: #913
final class Reg {
  /** @var array<string, object> */ private array $instances = [];
  private array $rev = [];
  function __construct(array $inst) { foreach ($inst as $k => $v) { $this->instances[$k] = $v; $this->rev[spl_object_id($v)] = $k; } }
  function has(string $n): bool { return isset($this->instances[$n]); }
  function register(string $name, object $t): void {
    if (isset($this->instances[$name])) { throw new Exception('dup'); }
    if (($this->rev[spl_object_id($t)] ?? null) !== null) { throw new Exception('reg'); }
    $this->instances[$name] = $t;
    $this->rev[spl_object_id($t)] = $name;
  }
  function getMap(): array { return $this->instances; }
}
abstract class Ty {
  private static ?Reg $r = null;
  const B = ['a' => TyA::class, 'b' => TyB::class];
  static function reg(): Reg { return self::$r ??= new Reg(array_map(static fn ($c) => new $c(), self::B)); }
  static function hasType(string $n): bool { return self::reg()->has($n); }
  static function addType(string $name, string|Ty $type): void {
    if (is_string($type)) { $type = new $type(); }
    self::reg()->register($name, $type);
  }
  static function map(): array { return array_map(static fn (Ty $t): string => $t::class, self::reg()->getMap()); }
}
final class TyA extends Ty {} final class TyB extends Ty {} final class TyC extends Ty {} final class TyD extends Ty {}
final class Factory {
  private bool $init = false;
  /** @param mixed[][] $cfg */
  function __construct(private readonly array $cfg = []) {}
  function go(): void { if (!$this->init) { $this->initTypes(); } }
  private function initTypes(): void {
    foreach ($this->cfg as $name => $c) {
      if (Ty::hasType($name)) { echo "override\n"; } else { Ty::addType($name, $c['class']); }
    }
    $this->init = true;
  }
}
function mk(array $t) { $t['c'] ??= ['class' => TyC::class]; $t['d'] ??= ['class' => TyD::class]; return $t; }
$f = new Factory(mk([]));
$f->go();
echo json_encode(array_keys(Ty::map())), "\n";
