<?php
// A format php rejects throws a ValueError, from a literal format and from a runtime one.
function t(callable $f): void
{
    try { var_dump($f()); } catch (\Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
t(fn() => sprintf('%y', 7));
t(fn() => sprintf('n % = 0, %d', 7));
t(fn() => sprintf('%5', 7));
t(fn() => sprintf('%5%|%d', 7, 8));
foreach (['%y', 'n % = %d', '%5', '%', '%ld', '%l', '%1$%|%d', '%5%', 'a%%b'] as $f) {
    t(fn() => sprintf($f, 7));
    t(fn() => vsprintf($f, [7]));
}
