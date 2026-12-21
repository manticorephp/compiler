<?php
// `$failed ?? false` over a bool local stored only inside a `catch`: unset on the happy path, php's null coalesces
function run(bool $throw): string
{
    try {
        if ($throw) { throw new \Exception('x'); }
    } catch (\Exception) {
        $failed = true;
    }
    return ($failed ?? false) ? 'failed' : 'ok';
}
echo run(false), ' ', run(true), "\n";
