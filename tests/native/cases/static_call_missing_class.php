<?php
// @allow-undefined-traps
// a static call on a class the program lacks (an uninstalled package) compiles; php's Error at the site

function esc(string $s): string
{
    return \Composer\Util\ProcessExecutor::escape($s) . '!';
}

function guarded(string $s): string
{
    if (class_exists('Composer\Util\ProcessExecutor')) {
        return esc($s);
    }
    return 'plain:' . $s;
}

echo guarded('a b'), "\n";
try {
    echo esc('x'), "\n";
} catch (\Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
