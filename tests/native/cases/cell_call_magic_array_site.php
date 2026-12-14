<?php
// `$e->getTrace()` over a cell receiver: one class answers an array, another a `__call` forwarder's cell

final class Repo
{
    public function __call(string $name, array $args): mixed
    {
        return ['magic', $name];
    }
}

final class Err
{
    public function getTrace(): array
    {
        return ['t1', 't2'];
    }
}

function traces(array $objs): int
{
    $n = 0;
    while ($e = array_pop($objs)) {
        $traces = $e->getTrace();
        array_unshift($traces, 'head');
        $n += count($traces);
    }
    return $n;
}

echo traces([new Err(), new Repo(), new Err()]), "\n";
