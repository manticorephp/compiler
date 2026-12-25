<?php

/**
 * The `__mir_bt_frames` a program gets when it never queries a trace: no
 * frames. Same name and shape as the real builder in
 * `backtrace.php`, so `Throwable::getTrace()` in `exceptions.php` needs no
 * variant of its own — exactly one of the two files is ever injected.
 *
 * Nothing captures the stack in this mode either (EmitLlvm only pushes frames
 * when the module needs a backtrace), so there is nothing to answer.
 *
 * @param string[] $names
 * @param int[] $lines
 * @param string[] $files
 * @return array<int,array<string,mixed>>
 */
function __mir_bt_frames(array $names, array $lines, string $file, array $files = [], int $limit = 0): array
{
    return [];
}
