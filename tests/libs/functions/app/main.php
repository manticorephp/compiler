<?php

class NoKey extends \OutOfBoundsException {}

final class Box implements \ArrayAccess, \Countable
{
    /** @var array<string, string> */
    private array $a = ['k' => 'v'];
    public function offsetExists(mixed $k): bool { return isset($this->a[$k]); }
    public function offsetGet(mixed $k): mixed { return $this->a[$k] ?? 'none'; }
    public function offsetSet(mixed $k, mixed $v): void { $this->a[$k] = $v; }
    public function offsetUnset(mixed $k): void { unset($this->a[$k]); }
    public function count(): int { return 42; }
}

final class Angry implements \ArrayAccess
{
    public function offsetExists(mixed $k): bool { return true; }
    public function offsetGet(mixed $k): mixed { throw new LogicNoKey("no $k"); }
    public function offsetSet(mixed $k, mixed $v): void {}
    public function offsetUnset(mixed $k): void {}
}

class LogicNoKey extends \LogicException {}

final class Name
{
    public function __construct(private string $n) {}
    public function __toString(): string { return "<{$this->n}>"; }
}

echo \Text\slug('  Hello Big World '), "\n", \Text\slug('A b', '_'), ' ', \Text\SEPARATOR, "\n";
print_r(\Text\frequencies(['one', 'two.', ' one', 'three,']));
echo \Text\self_check(), "\n";
echo \Text\total([1.5, 2]), ' ', \Text\joined(['x', 2, 3.5, true]), "\n";
foreach ([1, 1.5, 'str', true, null, [3, 4], new Box(), new NoKey('gone'), new Name('n')] as $v) {
    echo \Text\describe($v), "\n";
}
echo \Text\at(['a' => 'arr'], 'a'), ' ', \Text\at(new Box(), 'k'), ' ', \Text\at(new Box(), 'z'), "\n";
echo \Text\ratio('7', '2'), "\n", \Text\ratio('7', '0'), "\n";
try {
    \Text\ratio('7', 'x');
} catch (\RuntimeException $e) {
    $p = $e->getPrevious();
    echo "\n", $e->getMessage(), ' < ', get_class($p), ' ', $p->getMessage(), ' ', $p->getCode(), ' ', basename($e->getFile()), ':', $e->getLine(), "\n";
}
echo \Text\guarded(new Box(), 'k'), "\n", \Text\guarded(new Angry(), 'q'), "\n";
$xs = [100];
\Text\fill($xs, 4);
echo implode(',', $xs), "\n";
\Text\report('mean', 1, 2, 4);
echo \Text\day('2024-02-28'), "\n";
$live = new Name('last');
echo \Text\describe($live), "\n";

// ── values.php: ownership, by reference, defaults, null, exceptions across the boundary, two libraries, exit
class D { public function __construct(public string $n) {} public function __destruct() { echo "~{$this->n}\n"; } }
class T { public function __destruct() { throw new \DomainException('from dtor'); } }
class J implements \JsonSerializable { public function jsonSerialize(): mixed { return ['j' => 1]; } }
echo \Text\run(), ' ', \Other\run(), "\n";
echo \Text\drop(new D('one')), "\n";
$d = new D('two'); \Text\drop($d); echo "alive\n"; unset($d);
\Text\keep(new D('three')); echo count(\Text\keep(7)), "\n";
try { \Text\drop(new T()); } catch (\DomainException $e) { echo $e->getMessage(), "\n"; }
$a = 'x'; $b = [1, 2]; \Text\swap($a, $b); echo json_encode([$a, $b]), "\n";
try { \Text\chain(); } catch (\Exception $e) { echo $e->getMessage(), '<', $e->getPrevious()->getMessage(), "\n"; }
print_r(\Text\sorted(['a' => 1, 'b' => 5, 'c' => 3]));
echo \Text\eq(1, '1'), \Text\eq([1, 2], [1, 2]), \Text\eq('a', 'b'), \Text\eq(new D('e'), new D('e')), \Text\eq(1.0, 1), "\n";
echo \Text\js(['a' => new J(), 'b' => [1.5, null, true]]), \Text\nul(null), \Text\nul('s'), \Text\deflt(), \Text\deflt(1, [], 2.5), \Text\pick('ab'), "\n";
try { \Text\js("\xff"); } catch (\JsonException $e) { echo $e->getMessage(), "\n"; }
try { \Text\pick('q'); } catch (\UnexpectedValueException $e) { echo $e->getMessage(), ' ', $e->getLine(), "\n"; }
$g = (function () { yield \Text\run(); yield \Other\run(); })(); foreach ($g as $x) { echo $x, "\n"; }
$before = memory_get_usage(); for ($i = 0; $i < 100000; $i++) { \Text\js(['i' => $i, 's' => [new J()]]); \Text\sorted(['a' => $i, 'b' => 2]); \Text\eq([$i], ['x']); $p = "s$i"; $q = [$i]; \Text\swap($p, $q); try { \Text\pick('z'); } catch (\Exception $e) {} } unset($e, $p, $q);
echo memory_get_peak_usage() < 60000000 ? "flat\n" : "LEAK\n";
\Text\bail(3);
