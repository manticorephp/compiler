<?php
// A closure default joined with a cell parameter (`if (!$next) { $next = static fn... }`) segfaults.
// issue: #901
final class V {
    public static function sortByField(string $name, int $orientation = 1, ?Closure $next = null)
    {
        $raw = 3 <= func_num_args() ? func_get_arg(2) : false;
        if (! $next) { $next = static fn (): int => 0; }
        return static function ($a, $b) use ($name, $next, $orientation, $raw): int {
            $av = $a[$name]; $bv = $b[$name];
            if ($av === $bv) { return $next($a, $b); }
            return ($av > $bv ? 1 : -1) * $orientation;
        };
    }
}
$c = V::sortByField('k', -1);
echo $c(['k' => 1], ['k' => 2]), $c(['k' => 2], ['k' => 2]), "\n";
