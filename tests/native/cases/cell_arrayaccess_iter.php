<?php
// A mixed value holding an ArrayAccess / Iterator / IteratorAggregate: element reads / writes / appends / isset
// through offsetGet / offsetSet / offsetExists, foreach through the iterator protocol (getIterator's iterator
// released when the loop ends, breaks or returns), arrays and errors on the same sites.
final class Box implements ArrayAccess
{
    /** @var array<int|string, mixed> */
    private array $d = [];
    public function offsetExists(mixed $o): bool { echo "exists($o) "; return isset($this->d[$o]); }
    public function offsetGet(mixed $o): mixed { return $this->d[$o] ?? "none"; }
    public function offsetSet(mixed $o, mixed $v): void { if ($o === null) { $this->d[] = $v; } else { $this->d[$o] = $v; } }
    public function offsetUnset(mixed $o): void { unset($this->d[$o]); }
}

final class Nums implements Iterator
{
    private int $i = 0;
    public function __construct(private string $tag, private int $n) {}
    public function __destruct() { echo "~Nums ", $this->tag, "\n"; }
    public function current(): mixed { return $this->i * 10; }
    public function key(): mixed { return "k" . $this->i; }
    public function next(): void { $this->i++; }
    public function rewind(): void { $this->i = 0; }
    public function valid(): bool { return $this->i < $this->n; }
}

final class Agg implements IteratorAggregate
{
    public function __construct(private string $tag) {}
    public function getIterator(): Iterator { return new Nums($this->tag, 3); }
}

final class Plain
{
    public int $x = 1;
}

function mk(int $k): mixed
{
    return match ($k) { 0 => new Box(), 1 => new Nums("direct", 2), 2 => new Agg("agg"), 3 => [5, 6], 4 => new Plain(), default => 7 };
}

function walk(mixed $s): string
{
    $out = "";
    foreach ($s as $k => $v) {
        $out .= $k . "=" . $v . " ";
    }
    return $out;
}

function firstOf(mixed $s): mixed
{
    foreach ($s as $v) {
        return $v;
    }
    return null;
}

function upTo(mixed $s, int $lim): int
{
    $t = 0;
    foreach ($s as $v) {
        if ($v > $lim) {
            break;
        }
        $t += $v;
    }
    return $t;
}

$b = mk(0);
$b[1] = "one";
$b["k"] = 2;
$b[] = "app";
echo $b[1], " ", $b["k"], " ", $b[0], " ", $b[9], "\n";
var_dump(isset($b[1]), isset($b[5]));
echo "\n", $b[1] ?? "d1", " ", $b["zz"] ?? "d2", "\n";
$a = mk(3);
$a[] = 7;
echo $a[0] + $a[2], "\n";
echo walk(mk(1)), "\n";
echo walk(mk(2)), "\n";
echo walk(mk(3)), "\n";
var_dump(firstOf(mk(2)));
echo "after first\n";
var_dump(upTo(mk(2), 10));
echo "after upTo\n";
$p = mk(4);
try { echo $p[0]; } catch (\Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { $p[0] = 1; } catch (\Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { walk(mk(5)); } catch (\Throwable $e) { echo $e->getMessage(), "\n"; }
echo "end\n";
