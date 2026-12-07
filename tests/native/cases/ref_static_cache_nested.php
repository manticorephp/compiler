<?php
class M {
    public static function get(string $a, string $b): array
    {
        static $cache;
        $p = &$cache[$a][$b];
        if ($p === null) { $p = [$a . $b]; }
        return $p;
    }
}
echo json_encode(M::get('x', 'y')), "\n";
echo json_encode(M::get('x', 'z')), "\n";
echo json_encode(M::get('x', 'y')), "\n";
function memo(string $a, string $b): int
{
    static $cache;
    $p = &$cache[$a][$b];
    $p ??= 0;
    return ++$p;
}
echo memo('a', 'b'), memo('a', 'b'), memo('a', 'c'), "\n";
