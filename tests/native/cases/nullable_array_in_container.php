<?php
// `?array<K, V>` / `?T[]` in a docblock under a container (a tuple field, an element, a property's elements) keeps its
// null apart from `[]`: natively both were one word, so an empty array read back `=== null`
final class Tuples
{
    /** @var array<string, bool> */
    private static array $names = [];
    /** @var ?array<string, bool> */
    private static ?array $dyn = [];

    /** @return array{array<string, bool>, ?array<string, bool>} */
    private static function scan(int $n): array
    {
        $out = [];
        $dynamic = [];
        for ($i = 0; $i < $n; $i++) {
            if ($i === 1) {
                $out['k' . $i] = true;
            }
            if ($i === 3) {
                $dynamic['C'] = true;
            }
            if ($i === 5) {
                return [[], null];
            }
        }
        return [$out, $dynamic];
    }

    public static function run(int $n): void
    {
        [$u, $d] = self::scan($n);
        self::$names = $u;
        self::$dyn = $d;
        echo $n, ': ', $d === null ? 'null' : 'array ' . \count($d), ', ',
            self::$dyn === null ? 'null' : 'array ' . \count(self::$dyn), ', ', isset($d['C']) ? 'C' : '-', "\n";
        $props = $d === null || isset($d['C']) ? ['all' => 1] : $u;
        foreach ($props as $k => $_) {
            echo '  ', $k, "\n";
        }
    }
}
Tuples::run(0);
Tuples::run(2);
Tuples::run(4);
Tuples::run(7);

/** @return array{ids: ?int[], rest: ?list<string>} */
function named(int $n): array
{
    return ['ids' => $n > 0 ? [$n] : [], 'rest' => $n > 1 ? null : []];
}
foreach ([0, 1, 2] as $n) {
    $r = named($n);
    $ids = $r['ids'];
    echo $ids === null ? 'null' : 'array ' . \count($ids), ' ', $r['rest'] === null ? 'null' : 'array', ' ', $r['rest'] !== null ? 'set' : 'unset', "\n";
    foreach ($ids as $id) {
        echo '  ', $id + 1, "\n";
    }
}

final class Holder
{
    /** @var array<string, ?array<string, int>> */
    public array $m = [];

    /** @return array<int, ?string[]> */
    public function lists(): array
    {
        return [[], null, ['x']];
    }
}
$h = new Holder();
$h->m['e'] = [];
$h->m['n'] = null;
$h->m['v'] = ['a' => 1];
foreach ($h->m as $k => $v) {
    echo $k, ' ', $v === null ? 'null' : 'array ' . \count($v), ' ', isset($h->m[$k]) ? 'set' : 'unset', "\n";
}
foreach ($h->lists() as $i => $l) {
    echo $i, ' ', $l === null ? 'null' : 'array ' . \implode(',', $l), "\n";
}
