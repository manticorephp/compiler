<?php
// Iterator / IteratorAggregate foreach, Countable count(), ArrayAccess read / write / isset / unset, Stringable.
class Range implements Iterator {
  private int $i;
  public function __construct(private int $lo, private int $hi) { $this->i = $lo; }
  public function current(): int { return $this->i * 10; }
  public function key(): int { return $this->i; }
  public function next(): void { $this->i++; }
  public function rewind(): void { $this->i = $this->lo; }
  public function valid(): bool { return $this->i < $this->hi; }
}
class Coll implements IteratorAggregate, Countable, ArrayAccess {
  private array $d = [];
  public function getIterator(): Iterator { return new Range(0, count($this->d)); }
  public function count(): int { return count($this->d); }
  public function offsetExists(mixed $o): bool { return isset($this->d[$o]); }
  public function offsetGet(mixed $o): mixed { return $this->d[$o] ?? null; }
  public function offsetSet(mixed $o, mixed $v): void { if ($o === null) { $this->d[] = $v; } else { $this->d[$o] = $v; } }
  public function offsetUnset(mixed $o): void { unset($this->d[$o]); }
}
class Str implements Stringable { public function __toString(): string { return "str!"; } }
foreach (new Range(1, 4) as $k => $v) { echo "$k=$v "; }
echo "\n";
$c = new Coll();
$c[] = "a"; $c[] = "b"; $c["x"] = "c";
echo count($c), " ", $c[0], $c["x"], "\n";
var_dump(isset($c[1]), isset($c[9]));
unset($c[1]);
echo count($c), "\n";
foreach ($c as $k => $v) { echo "$k:$v "; }
echo "\n";
$s = new Str();
echo $s, " ", "x" . $s, " ", strlen((string)$s), "\n";
var_dump($s instanceof Stringable);
class Words implements Iterator
{
    private int $p = 0;
    public function __construct(private array $w) {}
    public function current(): string { return \strtoupper($this->w[$this->p]); }
    public function key(): string { return "w" . $this->p; }
    public function next(): void { $this->p++; }
    public function rewind(): void { $this->p = 0; }
    public function valid(): bool { return $this->p < \count($this->w); }
}
class Book implements IteratorAggregate
{
    public function getIterator(): Words { return new Words(["a", "bb", "ccc"]); }
}
foreach (new Book() as $bk => $bw) {
    if ($bw === "CCC") { break; }
    foreach (new Range(0, 2) as $n) { echo $bk, $bw, $n, " "; }
}
echo "\n";
$ws = new Words(["x", "y"]);
foreach ($ws as $w) { echo $w; }
foreach ($ws as $w) { echo $w; }
echo "\n";
