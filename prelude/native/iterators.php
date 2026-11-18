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
