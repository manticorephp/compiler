<?php
final class O { public function __construct(public int $v) {} }
function pick(int $k): mixed { return $k === 0 ? null : ($k === 1 ? [new O(1), new O(2)] : [1, 'a', 2.5]); }
function f(int $k): string {
    $c = pick($k);
    $out = "$k:";
    if ($c !== null) {
        /** @var array<int, mixed> $xs */
        $xs = $c;
        foreach ($xs as $x) { $out .= is_object($x) ? 'o' . $x->v : (string)$x; $out .= ','; }
    } else { $xs = $c; $out .= count($xs ?? []); }
    return $out . "\n";
}
echo f(0), f(1), f(2);
