<?php
// m17 wrong answers: a `[]` local read with two element classes, callable shims and `instanceof Closure`,
// a null-or-array local's element read, method_exists of a closure, a typed-buffer pop in a loop.
class D { /** @var array<int, int[]> */ public array $kids = [0 => [1, 2], 1 => [3], 2 => [], 3 => []]; /** @var int[] */ public array $top = [0]; }
function walk(D $d, int $n, array &$hits): void
{
    foreach ($d->kids[$n] as $k) {
        $hits[] = $k;
        walk($d, $k, $hits);
    }
}
function sorted(array $in): array { $o = []; foreach ($in as $x) { $o[] = $x * 10; } return $o; }
function collect(D $d): array
{
    $hits = [];
    foreach ($d->top as $k) {
        walk($d, $k, $hits);
        if ($k === 0) { $hits[] = 9; }
    }
    return sorted($hits);
}
echo implode(',', collect(new D())), "\n";

final class Inv { public function __invoke($v) { return true; } }
function cb(callable $c): bool { return $c instanceof Closure; }
var_dump(cb('strlen'), cb(fn() => 1), cb(new Inv()), cb([new Inv(), '__invoke']));
var_dump(method_exists(fn() => 1, '__invoke'), method_exists(fn() => 1, 'nope'));

final class Box
{
    /** @param ?string[] $out */
    public function __construct(int $v = 0, ?array &$out = null) { $out = ['c' . $v]; }
}
new Box(4, $c);
echo $c[0], "\n";

$g = new Manticore\Ds\Int32Array();
for ($i = 0; $i < 30000; $i++) { $g[] = $i; }
$sum = 0;
while (count($g) > 0) { $sum += $g->pop(); }
echo $sum, "\n";
