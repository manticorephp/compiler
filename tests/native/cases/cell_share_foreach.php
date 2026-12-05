<?php
// Cell `foreach` with ONE loop body (class-tables phase C, stdlib.md §84): a `mixed` subject is unwrapped at run time (Iterator,
// IteratorAggregate, nested aggregates, generators) and walked by one body; arrays and plain objects walk their view. 26 iterable classes
// behind `mixed`: keys, values, break / continue / return / goto / finally in the body, by-value copies, nested loops, TypeErrors, getIterator
// exceptions (their frames), visibility of the plain-object walk are php's.
$log = [];
function lg(string $s): void { global $log; $log[] = $s; }
class It0 implements Iterator { private int $p = 0; public function __construct(private array $d = [0, 1, 2]) {} public function current(): mixed { return $this->d[$this->p] . 'i0'; } public function key(): mixed { return 'k' . $this->p; } public function next(): void { $this->p++; } public function rewind(): void { $this->p = 0; lg('rw0'); } public function valid(): bool { return $this->p < count($this->d); } }
class Ag0 implements IteratorAggregate { public function getIterator(): Iterator { return new It0([0 * 10, 0 * 10 + 1]); } }
class It1 implements Iterator { private int $p = 0; public function __construct(private array $d = [1, 2, 3]) {} public function current(): mixed { return $this->d[$this->p] . 'i1'; } public function key(): mixed { return 'k' . $this->p; } public function next(): void { $this->p++; } public function rewind(): void { $this->p = 0; lg('rw1'); } public function valid(): bool { return $this->p < count($this->d); } }
class Ag1 implements IteratorAggregate { public function getIterator(): Iterator { return new It1([1 * 10, 1 * 10 + 1]); } }
class It2 implements Iterator { private int $p = 0; public function __construct(private array $d = [2, 3, 4]) {} public function current(): mixed { return $this->d[$this->p] . 'i2'; } public function key(): mixed { return 'k' . $this->p; } public function next(): void { $this->p++; } public function rewind(): void { $this->p = 0; lg('rw2'); } public function valid(): bool { return $this->p < count($this->d); } }
class Ag2 implements IteratorAggregate { public function getIterator(): Iterator { return new It2([2 * 10, 2 * 10 + 1]); } }
class It3 implements Iterator { private int $p = 0; public function __construct(private array $d = [3, 4, 5]) {} public function current(): mixed { return $this->d[$this->p] . 'i3'; } public function key(): mixed { return 'k' . $this->p; } public function next(): void { $this->p++; } public function rewind(): void { $this->p = 0; lg('rw3'); } public function valid(): bool { return $this->p < count($this->d); } }
class Ag3 implements IteratorAggregate { public function getIterator(): Iterator { return new It3([3 * 10, 3 * 10 + 1]); } }
class It4 implements Iterator { private int $p = 0; public function __construct(private array $d = [4, 5, 6]) {} public function current(): mixed { return $this->d[$this->p] . 'i4'; } public function key(): mixed { return 'k' . $this->p; } public function next(): void { $this->p++; } public function rewind(): void { $this->p = 0; lg('rw4'); } public function valid(): bool { return $this->p < count($this->d); } }
class Ag4 implements IteratorAggregate { public function getIterator(): Iterator { return new It4([4 * 10, 4 * 10 + 1]); } }
class It5 implements Iterator { private int $p = 0; public function __construct(private array $d = [5, 6, 7]) {} public function current(): mixed { return $this->d[$this->p] . 'i5'; } public function key(): mixed { return 'k' . $this->p; } public function next(): void { $this->p++; } public function rewind(): void { $this->p = 0; lg('rw5'); } public function valid(): bool { return $this->p < count($this->d); } }
class Ag5 implements IteratorAggregate { public function getIterator(): Iterator { return new It5([5 * 10, 5 * 10 + 1]); } }
class It6 implements Iterator { private int $p = 0; public function __construct(private array $d = [6, 7, 8]) {} public function current(): mixed { return $this->d[$this->p] . 'i6'; } public function key(): mixed { return 'k' . $this->p; } public function next(): void { $this->p++; } public function rewind(): void { $this->p = 0; lg('rw6'); } public function valid(): bool { return $this->p < count($this->d); } }
class Ag6 implements IteratorAggregate { public function getIterator(): Iterator { return new It6([6 * 10, 6 * 10 + 1]); } }
class It7 implements Iterator { private int $p = 0; public function __construct(private array $d = [7, 8, 9]) {} public function current(): mixed { return $this->d[$this->p] . 'i7'; } public function key(): mixed { return 'k' . $this->p; } public function next(): void { $this->p++; } public function rewind(): void { $this->p = 0; lg('rw7'); } public function valid(): bool { return $this->p < count($this->d); } }
class Ag7 implements IteratorAggregate { public function getIterator(): Iterator { return new It7([7 * 10, 7 * 10 + 1]); } }
class AgT implements IteratorAggregate { public function getIterator(): Traversable { return new It1(['t', 'u']); } }
class AgAg implements IteratorAggregate { public function getIterator(): Traversable { return new AgT; } }
class AgGen implements IteratorAggregate { public function getIterator(): Generator { yield 'a' => 1; yield 'b' => 2; } }
class AgBad implements IteratorAggregate { public function getIterator(): Traversable { throw new RuntimeException('bad getIterator'); } }
class AgArr implements IteratorAggregate { public function getIterator(): Traversable { return new ArrayIterator(['x' => 1, 'y' => 2]); } }
#[AllowDynamicProperties] class Plain { public $a = 1; public $d; public function __construct() { $this->dyn = 'dyn'; } public function inside(): array { $r = []; foreach ($this as $k => $v) { $r[] = "$k=" . json_encode($v); } return $r; } }
class Plain2 { public int $n = 5; public ?string $s = 'q'; }
class AgArr2 implements IteratorAggregate { public function __construct(private array $a) {} public function getIterator(): Traversable { return new ArrayIterator($this->a); } }
set_error_handler(function (int $n, string $m): bool { throw new Error($m); });
function cls(Throwable $e): string { return $e instanceof RuntimeException ? 'RuntimeException' : 'Err'; }
function gen3(): Generator { yield 1; yield 2; yield 3; }
function walk(mixed $x): string {
    $r = [];
    try {
        foreach ($x as $k => $v) { $r[] = $k . '=' . json_encode($v); }
    } catch (Throwable $e) { $r[] = cls($e) . ':' . $e->getMessage(); }
    return implode(',', $r);
}
function vals(mixed $x): string { $r = ''; foreach ($x as $v) { $r .= json_encode($v) . ';'; } return $r; }
function brk(mixed $x): string {
    $r = [];
    foreach ($x as $k => $v) {
        if ($k === 'k1' || $k === 'b' || $k === 1) { continue; }
        $r[] = "$k:" . json_encode($v);
        if (count($r) >= 2) { break; }
    }
    return implode('|', $r);
}
function ret(mixed $x): string { foreach ($x as $k => $v) { if ($v !== null) { return "first $k=" . json_encode($v); } } return 'none'; }
function fin(mixed $x): string {
    $r = '';
    foreach ($x as $v) {
        try { if (is_int($v) && $v > 1) { return $r . 'ret' . $v; } $r .= json_encode($v) . ','; } finally { $r .= 'f'; }
    }
    return $r;
}
function jmp(mixed $x): string {
    $n = 0;
    foreach ($x as $v) { $n++; if ($n === 2) { goto out; } }
    out:
    return "n=$n";
}
function nest(mixed $x, mixed $y): string {
    $r = [];
    foreach ($x as $a) { foreach ($y as $b) { $r[] = json_encode($a) . json_encode($b); if (count($r) > 5) { break 2; } } }
    return implode(',', $r);
}
function lst(mixed $x): string { $r = ''; foreach ($x as [$p, $q]) { $r .= "$p$q;"; } return $r; }
function keysOnly(mixed $x): string { $r = ''; foreach ($x as $k => $_) { $r .= json_encode($k) . ';'; } return $r; }
function modify(mixed $x): string { $r = ''; foreach ($x as $v) { $r .= json_encode($v); $x = null; } return $r; }
$subjects = [];
for ($i = 0; $i < 8; $i++) { $c = "It$i"; $subjects[] = new $c; $c = "Ag$i"; $subjects[] = new $c; }
$subjects[] = new AgT; $subjects[] = new AgAg; $subjects[] = new AgGen; $subjects[] = new AgArr; $subjects[] = new ArrayObject(['p' => 1, 'q' => [2]]);
$subjects[] = new ArrayIterator([5, 6]); $subjects[] = gen3(); $subjects[] = new Plain; $subjects[] = new Plain2; $subjects[] = [1, 2, 3]; $subjects[] = ['k1' => 'a', 'b' => 'c', 'd' => 'e'];
$subjects[] = []; $subjects[] = null; $subjects[] = 5; $subjects[] = 'str'; $subjects[] = new stdClass; $subjects[] = new AgBad;
foreach ($subjects as $n => $s) {
    $label = is_object($s) ? get_class($s) : gettype($s);
    echo "== $n $label\n";
    echo ' walk ', walk($s), "\n";
    if ($s instanceof Generator) { continue; }
    try { echo ' vals ' . vals($s) . "\n"; } catch (Throwable $e) { echo ' vals ! ', cls($e), ': ', $e->getMessage(), "\n"; }
    foreach (['brk', 'ret', 'fin', 'jmp', 'keysOnly'] as $f) {
        try { echo " $f " . $f($s) . "\n"; } catch (Throwable $e) { echo " $f ! ", cls($e), ': ', $e->getMessage(), "\n"; }
    }
    try { echo ' nest ' . nest($s, [1, 2]) . '/' . nest([7, 8], $s) . "\n"; } catch (Throwable $e) { echo ' nest ! ', cls($e), ': ', $e->getMessage(), "\n"; }
    try { echo ' modify ' . modify($s) . "\n"; } catch (Throwable $e) { echo ' modify ! ', cls($e), ': ', $e->getMessage(), "\n"; }
}
echo 'lst ', lst([[1, 2], [3, 4]]), lst(new ArrayIterator([[5, 6]])), lst(new AgArr2([[7, 8]])), "\n";
echo 'plain inside ', implode(',', (new Plain)->inside()), "\n";
try { foreach (new AgBad as $v) { } } catch (RuntimeException $e) {
    echo $e->getMessage(), '@', $e->getLine(), ':', implode(',', array_map(fn($f) => $f['function'] . '@' . ($f['line'] ?? '?'), $e->getTrace())), "\n";
}
function boom(mixed $x): void { foreach ($x as $v) { } }
try { boom(new AgBad); } catch (RuntimeException $e) {
    echo $e->getMessage(), '@', $e->getLine(), ':', implode(',', array_map(fn($f) => $f['function'] . '@' . ($f['line'] ?? '?'), $e->getTrace())), "\n";
}
echo implode(',', $log), "\n";
