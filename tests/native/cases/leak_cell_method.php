<?php
// Method calls on erased receivers go through shared helpers (stdlib.md §84): owned results (strings, arrays, objects, boxed ints),
// computed arguments (the lookup helper first), __call arms, exceptions thrown by the callee or by the lookup, and cell foreach over
// iterators that throw or end early keep memory flat.
final class Gen { public function __construct(public string $s) {} }
class A0 { public function text(int $i): string { return 'a' . $i . str_repeat('x', 40); } public function arr(int $i): array { return [$i, 'v' . $i, [$i]]; } public function obj(string $s): Gen { return new Gen($s . 'o'); } public function num(int $i): int { return $i + 1; } public function boom(string $m): int { throw new RuntimeException($m); } }
class A1 { public function text(int $i): string { return 'b' . $i; } public function arr(int $i): array { return [$i]; } public function obj(string $s): Gen { return new Gen($s . 'p'); } public function num(int $i): int { return $i + 2; } public function boom(string $m): int { return strlen($m); } public function __call($n, $a) { return 'call:' . $n . json_encode($a); } }
class A2 { public function __call($n, $a) { return 'm2:' . $n . ':' . count($a) . str_repeat('y', 30); } }
final class It implements Iterator
{
    private int $i = 0;
    public function __construct(private int $n, private bool $bad = false) {}
    public function current(): mixed { return 'e' . $this->i . str_repeat('z', 20); }
    public function key(): mixed { return $this->i; }
    public function next(): void { $this->i++; }
    public function rewind(): void { $this->i = 0; }
    public function valid(): bool { if ($this->bad && $this->i === 2) { throw new LogicException('it'); } return $this->i < $this->n; }
}
final class Agg implements IteratorAggregate { public function __construct(private int $n, private bool $bad = false) {} public function getIterator(): Traversable { return new It($this->n, $this->bad); } }
function mk(int $k): mixed { return match ($k % 3) { 0 => new A0, 1 => new A1, default => new A2 }; }
function itr(int $k): mixed { return $k % 2 ? new Agg(3 + $k % 4, $k % 5 === 0) : new It(2 + $k % 3, $k % 7 === 0); }
function use1(mixed $o, int $i): int
{
    $r = $o->arr($i);
    $g = $o->obj('s' . $i);
    $n = strlen((string)$o->text($i)) + (is_array($r) ? count($r) : strlen($r)) + strlen(is_object($g) ? $g->s : $g) + (int)$o->num($i + 1);
    try { $n += strlen((string)$o->boom('b' . $i)); } catch (RuntimeException $e) { $n += strlen($e->getMessage()); }
    return $n;
}
function walk(mixed $x): int
{
    $t = 0;
    try { foreach ($x as $k => $v) { $t += strlen($v) + $k; if ($t > 200) { break; } } } catch (LogicException $e) { $t += 1; }
    return $t;
}
function first(mixed $x): int { foreach ($x as $v) { return strlen($v); } return 0; }
function work(int $i): int
{
    $o = mk($i);
    return use1($o, $i) + walk(itr($i)) + first(itr($i + 1));
}
$n = 0;
for ($i = 0; $i < 3000; $i++) { $n += work($i); }
$before = memory_get_peak_usage();
for ($i = 0; $i < 150000; $i++) { $n += work($i); }
$after = memory_get_peak_usage();
echo $n > 0 ? "ran\n" : "none\n";
echo $after - $before < 2000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
