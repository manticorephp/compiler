<?php

namespace Text;

function parse_int(string $s): int
{
    if (!\preg_match('/^-?[0-9]+$/', $s)) {
        throw new \InvalidArgumentException("not a number: $s", 7);
    }
    return (int)$s;
}

/** Exceptions: a throw, a catch by class, a finally, a chain, one a library raise makes. */
function ratio(string $a, string $b): string
{
    try {
        return (string)\intdiv(parse_int($a), parse_int($b));
    } catch (\DivisionByZeroError $e) {
        return 'zero (' . $e->getMessage() . ')';
    } catch (\InvalidArgumentException | \TypeError $e) {
        throw new \RuntimeException('ratio failed', 1, $e);
    } finally {
        echo '[', $a, '/', $b, ']';
    }
}

/** What the application's function throws passes through, its own classes included. */
function guarded(\ArrayAccess $box, string $k): string
{
    try {
        return 'got ' . $box->offsetGet($k);
    } catch (\LogicException $e) {
        return \get_class($e) . ' caught: ' . $e->getMessage() . ' at line ' . $e->getLine();
    }
}

/** @param int[] $xs */
function fill(array &$xs, int $n): void
{
    for ($i = 0; $i < $n; $i++) {
        $xs[] = $i * $i;
    }
}

function report(string $title, int ...$ns): void
{
    \printf("%s: %05.2f\n", $title, \array_sum($ns) / \max(1, \count($ns)));
    echo \str_pad($title, 8, '.'), \PHP_EOL;
    \var_dump($ns);
}

function day(string $when): string
{
    $d = new \DateTime($when, new \DateTimeZone('UTC'));
    $d->modify('+1 day');
    return $d->format('Y-m-d');
}
