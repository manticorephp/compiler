<?php
// `array<TKey, int>` with an unbound template key: a cell-keyed map, not a list
/** @template TKey of array-key */
class A { /** @var array<TKey, int> */ private array $i = []; public function s($k) { $this->i[$k] = 7; $this->i['zz'] = 8; } public function f() { foreach ($this->i as $k => $v) { if ($v === 7) { return $k; } } } }
class B { /** @var array<TKey, int> */ private array $i = []; public function s($k) { $this->i[$k] = 7; } public function f() { foreach ($this->i as $k => $v) { if ($v === 7) { return $k; } } } }
$a = new A; $a->s('q' . 1); var_dump($a->f()); $b = new B; $b->s('q' . 2); var_dump($b->f());
class D { /** @var array<array-key, int> */ private array $i = []; /** @var array<class-string, int> */ private array $c = []; public function s($k) { $this->i[$k] = 7; $this->c[$k] = 7; } public function f() { return [array_search(7, $this->i), array_search(7, $this->c), array_keys($this->i)]; } }
$d = new D; $d->s('q' . 3); var_dump($d->f()); $d = new D; $d->s(4); var_dump($d->f()); $b = new B; $b->s(5); var_dump($b->f());
/** @template T */
class L { /** @var array<T, string> */ public array $m = []; /** @param array<T, string> $m */ public function __construct(array $m) { $this->m = $m; } public function first() { foreach ($this->m as $k => $v) { return [$k, $v]; } } }
var_dump((new L(['x' . 1 => 'v']))->first(), (new L(['a', 'b']))->first());
class RingBuffer implements \ArrayAccess
{
    /** @var array<int, TValue> */
    private array $values = [];
    /** @var array<TKey, int> */
    private array $indices = [];
    private int $cursor = 0;

    public function __construct(
        private int $size,
    ) {
    }

    public function offsetExists(mixed $key): bool
    {
        return isset($this->indices[$key]);
    }

    public function offsetGet(mixed $key): mixed
    {
        if (!isset($this->indices[$key])) {
            throw new OutOfBoundsException(\sprintf('The index "%s" does not exist.', $key));
        }

        return $this->values[$this->indices[$key]];
    }

    public function offsetSet(mixed $key, mixed $value): void
    {
        if (false !== ($keyToRemove = array_search($this->cursor, $this->indices))) {
            unset($this->indices[$keyToRemove]);
        }

        $this->values[$this->cursor] = $value;
        $this->indices[$key] = $this->cursor;

        $this->cursor = ($this->cursor + 1) % $this->size;
    }

    public function offsetUnset(mixed $key): void
    {
        if (isset($this->indices[$key])) {
            $this->values[$this->indices[$key]] = null;
            unset($this->indices[$key]);
        }
    }
}
class Buf {
    /** @var RingBuffer<string, mixed> */
    private RingBuffer $buffer;
    public function __construct(int $n) { $this->buffer = new RingBuffer($n); }
    public function read(string $p, string $l): mixed {
        $h = $p . '//' . $l;
        if (!isset($this->buffer[$h])) { $this->buffer[$h] = ['N' => 'v' . $l]; }
        return $this->buffer[$h];
    }
}
$b = new Buf(3);
foreach (['en', 'uk', 'ro', 'fr', 'en', 'uk', 'en', 'pl', 'cz', 'en', 'ro'] as $l) { echo $l, '=', $b->read('p', $l)['N'], "\n"; }
