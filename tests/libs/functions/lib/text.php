<?php

namespace Text;

const SEPARATOR = '-';

/** Strings: concatenation, the stdlib, a static variable. */
function slug(string $s, string $sep = SEPARATOR): string
{
    static $made = 0;
    $made++;
    $s = \strtolower(\trim($s));
    $out = '';
    foreach (\explode(' ', $s) as $w) {
        if ($w !== '') {
            $out .= ($out === '' ? '' : $sep) . $w;
        }
    }
    return $out . '#' . $made;
}

/** @param string[] $words @return array<string, int> */
function frequencies(array $words): array
{
    $n = [];
    foreach ($words as $w) {
        $w = \ucfirst(\trim($w, " \t.,"));
        $n[$w] = ($n[$w] ?? 0) + 1;
    }
    \ksort($n);
    return $n;
}

/** An array of anything: the library calls it with ints, the application with strings. */
function total(array $xs): int|float
{
    return \array_sum($xs);
}

function joined(array $xs, string $by = ', '): string
{
    return \implode($by, $xs);
}

function self_check(): string
{
    return joined([1, 2]) . '|' . joined(['a', 'b'], '+') . '|' . total([1, 2]);
}

/** Mixed values: tests, conversions, element reads. */
function describe(mixed $v): string
{
    if (\is_array($v)) {
        return 'array of ' . \count($v) . ', first ' . describe($v[0] ?? null);
    }
    if ($v instanceof \Throwable) {
        return 'throwable ' . $v->getMessage();
    }
    if ($v instanceof \Countable) {
        return 'countable ' . \count($v);
    }
    if ($v === null) {
        return 'null';
    }
    return \gettype($v) . ' ' . (string)$v;
}

function at(mixed $v, int|string $k): mixed
{
    return $v[$k];
}
