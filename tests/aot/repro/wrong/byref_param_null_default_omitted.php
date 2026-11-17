<?php
// An omitted by-reference parameter whose default is null reads non-null inside the callee (`?array &$out = null`)
// issue: #749
final class W
{
    /** @param array<string, bool>|null $out */
    public static function walk(int $n, ?array &$out = null): int
    {
        if ($out !== null) {
            $out['x'] = true;
            return 1;
        }
        return 2;
    }
}
function f(?array &$out = null): string
{
    return $out === null ? "null" : "set";
}
echo W::walk(5), "\n";
$o = [];
echo W::walk(5, $o), " ", count($o), "\n";
echo W::walk(6), "\n";
echo f(), "\n";
