<?php
function check(string $params): string {
    $isInvalid = static fn (string $p): bool => $p !== '' && !str_contains($p, '=');
    return match ([]) {
        array_filter(explode(';', $params), $isInvalid) => 'ok:' . $params,
        default => throw new InvalidArgumentException("bad: $params"),
    };
}
echo check('a=1;b=2'), "\n";
try { echo check('a=1;bad'), "\n"; } catch (InvalidArgumentException $e) { echo $e->getMessage(), "\n"; }
$k = [1, 2];
echo match ($k) { [1, 2] => "pair", default => "other" }, "\n";
echo match ($k) { [2, 1] => "swap", default => "other" }, "\n";
