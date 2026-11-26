<?php
// A cell-element param the callee only reads takes the caller's typed buffer as it is: no cell-hinted copy per call.
/** @param array<string, bool> $m */
function look(string $k, array $m): ?bool
{
    if (!isset($m[$k])) {
        return null;
    }
    $n = 0;
    foreach ($m as $v) {
        $n += $v ? 1 : 0;
    }
    return $m[$k] && $n > 0 && \count($m) > 0;
}

/** @param array<string, bool> $m */
function put(string $k, array $m): int
{
    $m[$k] = true;
    $n = 0;
    foreach ($m as $v) {
        $n += $v ? 1 : 0;
    }
    return $n;
}

/** @param ?array<string, bool> $m */
function via(array $keys, ?array $m = null): int
{
    $m ??= ['a' => true];
    $n = 0;
    foreach ($keys as $k) {
        $r = look($k, $m);
        $n += $r === true ? 1 : ($r === false ? 10 : 100);
        $n += put($k, $m) * 1000;
    }
    return $n;
}

$typed = ['a' => true, 'b' => false];
echo via(['a', 'b', 'c'], $typed), "\n";
echo via(['a', 'z']), "\n";
var_dump(look('b', $typed), look('a', $typed), put('q', $typed));
$big = [];
for ($i = 0; $i < 2000; $i++) {
    $big['k' . $i] = $i % 3 === 0;
}
$keys = \array_keys($big);
$t = 0;
foreach ($keys as $k) {
    $t += look($k, $big) === true ? 1 : 0;
}
echo $t, ' ', via(['k3', 'k4'], $big), "\n";

/** @param ?array<string, bool> $m */
function viaLook(array $keys, ?array $m = null): int
{
    $m ??= ['a' => true];
    $n = 0;
    foreach ($keys as $k) {
        $n += look($k, $m) === true ? 1 : 0;
    }
    return $n;
}

echo viaLook($keys, $big), ' ', viaLook(['a']), "\n";
