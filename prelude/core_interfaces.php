<?php

/**
 * php's core interfaces — Traversable, Iterator, IteratorAggregate, ArrayAccess,
 * Countable, JsonSerializable, Serializable, Stringable. Interfaces ONLY, injected into EVERY
 * program ahead of exceptions.php: any class may implement one, and Throwable
 * extends Stringable. The SPL classes built on them live in spl_iterators.php,
 * demand-gated.
 */

/**
 * php's core interfaces, DECLARED. Undeclared, a hint naming one erased: a
 * `private Iterator $inner` property typed `unknown`, and a method call through
 * it dispatched blind — `$this->inner->current()` over an ArrayIterator read
 * back garbage. The runtime's own special cases (foreach over an Iterator or an
 * IteratorAggregate, `instanceof Traversable`) still key off these names.
 */
interface Traversable
{
}

interface Iterator extends Traversable
{
    public function current(): mixed;
    public function key(): mixed;
    public function next(): void;
    public function rewind(): void;
    public function valid(): bool;
}

interface IteratorAggregate extends Traversable
{
    public function getIterator(): Traversable;
}

interface ArrayAccess
{
    public function offsetExists(mixed $offset): bool;
    public function offsetGet(mixed $offset): mixed;
    public function offsetSet(mixed $offset, mixed $value): void;
    public function offsetUnset(mixed $offset): void;
}

interface Countable
{
    public function count(): int;
}

interface JsonSerializable
{
    public function jsonSerialize(): mixed;
}

/**
 * php's Stringable. No class has to name it: every class that declares
 * `__toString` implements it implicitly ({@see \Compile\Mir\Passes\LowerClasses}).
 */
interface Stringable
{
    public function __toString(): string;
}


interface Serializable
{
    public function serialize();

    public function unserialize(string $data);
}

function is_iterable(mixed $value): bool
{
    return \is_array($value) || $value instanceof \Traversable;
}

function is_countable(mixed $value): bool
{
    return \is_array($value) || $value instanceof \Countable;
}

/** The walk behind a yielding `foreach` over an erased base ({@see \Compile\Mir\Passes\SpillFreshBases}). No foreach here: it would come straight back. */
function __mc_iter_any(mixed $it): \Generator
{
    while ($it instanceof \IteratorAggregate) { $it = $it->getIterator(); }
    if ($it instanceof \Iterator) {
        for ($it->rewind(); $it->valid(); $it->next()) {
            $v = $it->current();
            yield $it->key() => $v;
        }
        return;
    }
    if (\is_object($it)) { $it = __mc_public_object_vars($it); }
    if (\is_array($it)) {
        $keys = \array_keys($it);
        $n = \count($keys);
        for ($i = 0; $i < $n; $i = $i + 1) {
            $k = $keys[$i];
            yield $k => $it[$k];
        }
    }
}

/**
 * `get_object_vars($o)` from inside class `$scope`: `(array)` carries each property's
 * visibility in its key (`"\0*\0p"` protected, `"\0C\0p"` private). `$related` names the classes whose objects
 * show the protected members: `$scope`, its parents and the classes below it (the front end knows them); `C::p` names
 * a protected member a class off that lineage shows (one a common ancestor declares).
 * @param string[] $related
 * @return array<string, mixed>
 */
function __mc_scoped_object_vars(object $o, string $scope, array $related = []): array
{
    $cls = \get_class($o);
    $rel = \in_array($cls, $related, true);
    $out = [];
    foreach ((array)$o as $k => $v) {
        $k = (string)$k;
        if ($k !== '' && $k[0] === "\0") {
            $end = \strpos($k, "\0", 1);
            $owner = \substr($k, 1, $end - 1);
            $k = \substr($k, $end + 1);
            if ($owner === "*" ? !$rel && !\in_array($cls . '::' . $k, $related, true) : $owner !== $scope) { continue; }
        }
        $out[$k] = $v;
    }
    return $out;
}
