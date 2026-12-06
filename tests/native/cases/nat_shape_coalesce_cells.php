<?php
// `??` over a shape field the front end typed while the buffer holds cells (a mixed literal).
/** @param array{debug?: bool, env?: string, max?: int, ratio?: float, node?: N} $o */
function process(array $o): string
{
    $env = $o['env'] ?? 'prod';
    $debug = $o['debug'] ?? false;
    $max = $o['max'] ?? 1000;
    $r = $o['ratio'] ?? 0.5;
    $n = $o['node'] ?? null;
    return "$env " . ($debug ? '1' : '0') . " $max $r " . ($n === null ? '-' : $n->k);
}
final class N { public function __construct(public int $k) {} }
echo process(['env' => 'dev', 'debug' => true, 'max' => 500, 'ratio' => 1.5, 'node' => new N(4)]), "\n";
echo process(['debug' => false]), "\n";
echo process(['env' => null, 'max' => null]), "\n";
