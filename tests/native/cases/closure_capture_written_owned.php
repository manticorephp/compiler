<?php
// @nbe-check
// a by-value capture the closure element-writes (`use ($resolving)` then `$resolving[$k] = true`): the closure frame takes
// its own count at entry, as the plan owns it, so the write separates from the env and the exit drop balances
function rs(string $value, array $resolving = []): string
{
    if ($value[0] === '%') {
        $resolving[$value] = true;
        return rs(\substr($value, 1), $resolving);
    }
    if ($value[0] === '!') {
        $f = function () use ($resolving, $value) { $resolving[$value] = true; return rs(\substr($value, 1), $resolving); };
        return $f();
    }
    return $value . \count($resolving);
}
for ($i = 0; $i < 3; $i++) {
    echo rs('%!%a'), "\n";
}
