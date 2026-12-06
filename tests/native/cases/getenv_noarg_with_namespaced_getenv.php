<?php
namespace Lib {
    function getenv(string $n = ''): string { return 'ns:' . $n; }
    function f(): string { return getenv('X'); }
    function all(): int { return \count(\getenv()) > 0 ? 1 : 0; }
}
namespace {
    echo Lib\f(), ' ', Lib\all(), ' ', getenv('NO_SUCH_VAR_ZZ') === false ? 'unset' : 'set', "\n";
}
