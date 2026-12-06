<?php
namespace Lib {
    function getenv(string $n = ''): string { return 'ns:' . $n; }
    function f(): string { return getenv('X'); }
}
namespace App\Proc {
    function env(): int { $e = getenv(); return \is_array($e) && \count($e) > 0 ? 1 : 0; }
}
namespace {
    echo \Lib\f(), ' ', \App\Proc\env(), "\n";
}
