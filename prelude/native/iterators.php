<?php

// Native-backend runtime in PHP: iterator_to_array / iterator_count without the prelude's generator arm (native
// has no generators: every Traversable is an array, an IteratorAggregate or an Iterator object). Reached through
// Lower::ROUTES.

/** @return mixed[] */
function __nat_iterator_to_array(mixed $iterator, bool $preserve_keys = true): array
{
    if (is_array($iterator)) {
        if ($preserve_keys) {
            return $iterator;
        }
        /** @var mixed[] $out */
        $out = [];
        foreach ($iterator as $v) {
            $out[] = $v;
        }
        return $out;
    }
    if ($iterator instanceof IteratorAggregate) {
        return __nat_iterator_to_array($iterator->getIterator(), $preserve_keys);
    }
    if (!($iterator instanceof Iterator)) {
        throw new TypeError('iterator_to_array(): Argument #1 ($iterator) must be of type Traversable|array, ' . get_debug_type($iterator) . ' given');
    }
    /** @var mixed[] $out */
    $out = [];
    $iterator->rewind();
    while ($iterator->valid()) {
        if ($preserve_keys) {
            $out[$iterator->key()] = $iterator->current();
        } else {
            $out[] = $iterator->current();
        }
        $iterator->next();
    }
    return $out;
}

function __nat_iterator_count(mixed $iterator): int
{
    if (is_array($iterator)) {
        return count($iterator);
    }
    if ($iterator instanceof IteratorAggregate) {
        return __nat_iterator_count($iterator->getIterator());
    }
    if (!($iterator instanceof Iterator)) {
        throw new TypeError('iterator_count(): Argument #1 ($iterator) must be of type Traversable|array, ' . get_debug_type($iterator) . ' given');
    }
    $n = 0;
    $iterator->rewind();
    while ($iterator->valid()) {
        $n++;
        $iterator->next();
    }
    return $n;
}

/**
 * The Iterator a foreach over an IteratorAggregate drives: getIterator() again while it answers another aggregate
 * (php's zend_user_it_get_new_iterator). Reached from the lowering of such a foreach (Routes: `getIterator`).
 */
function __nat_iter_of(Traversable $t): Iterator
{
    while (!($t instanceof Iterator)) {
        if (!($t instanceof IteratorAggregate)) {
            throw new Exception('Objects returned by getIterator() must be traversable or implement interface Iterator');
        }
        $c = get_class($t);
        $n = $t->getIterator();
        if (!($n instanceof Traversable)) {
            throw new Exception('Objects returned by ' . $c . '::getIterator() must be traversable or implement interface Iterator');
        }
        $t = $n;
    }
    return $t;
}

/**
 * The Iterator a `foreach` over a `mixed` subject drives (an Iterator is its own, an aggregate's getIterator() until an
 * Iterator), or null for anything that is not Traversable (the array / plain object walk). One body per loop, not per iterator kind
 * (Routes: TRAV_ITER; LowerCellObjects::cellForeachObj).
 */
function __nat_trav_iter(mixed $c): ?Iterator
{
    return $c instanceof Traversable ? __nat_iter_of($c) : null;
}
