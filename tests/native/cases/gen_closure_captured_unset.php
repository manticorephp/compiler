<?php
function mk(mixed $body): Closure {
    return static function ($size) use ($body) {
        foreach ($body as $i => $part) {
            unset($body[$i]);
            yield $part;
        }
        yield count($body);
    };
}
foreach (mk(['a', 'b'])(1) as $p) { echo $p; }
echo "\n";
foreach (mk(['x' => 1, 'y' => 2, 'z' => 3])(1) as $p) { echo $p; }
echo "\n";
