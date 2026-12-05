<?php
// The erased (unspecialized) array_merge releases its argument literal's array elements buffer-only, leaking one reference per merged string per call.
// issue: #813
final class P
{
}
final class W
{
    /** @return string[] */
    private static function a(string $c, int $i): array
    {
        /** @var string[] $out */
        $out = [];
        $out[] = $c . '__m' . (string)$i;
        $out[] = $c . '__m' . (string)$i . '$erased';
        return $out;
    }
    /** @return string[] */
    private static function b(int $i): array
    {
        return $i % 3 === 0 ? ['y' . (string)$i] : [];
    }
    public static function run(int $n): int
    {
        $t = 0;
        for ($i = 0; $i < $n; $i++) {
            /** @var string[] $extra */
            $extra = \array_merge(self::a('C', $i), self::b($i));
            foreach ($extra as $e) {
                $t += \strlen($e);
            }
        }
        return $t;
    }
}
// more argument shapes than Monomorphize specializes: array_merge stays generic (cell elements)
$k = \count(\array_merge([1], [2])) + \count(\array_merge([1.5], [2.5])) + \count(\array_merge([true], [false]))
    + \count(\array_merge(['a' => 1], ['b' => 2])) + \count(\array_merge(['a' => 's'], ['b' => 't']))
    + \count(\array_merge([[1]], [[2]])) + \count(\array_merge([new P()], [new P()])) + \count(\array_merge([['x']], [['y']]))
    + \count(\array_merge(['a' => 1.5], ['b' => 2.5])) + \count(\array_merge([null], [null]));
$m0 = memory_get_peak_usage();
$t = $k;
for ($r = 0; $r < 200; $r++) {
    $t += W::run(5000);
}
$mb = (memory_get_peak_usage() - $m0) >> 20;
echo $t, "\n", $mb < 4 ? "flat\n" : "LEAK\n";
