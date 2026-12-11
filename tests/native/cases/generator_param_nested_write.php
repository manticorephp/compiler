<?php
final class D {
    /** @param array<string, mixed> $params @return Generator<int, string> */
    public function pre(array $params): Generator {
        unset($params['opts']['flags']);
        if (isset($params['opts']) && $params['opts'] !== []) { yield json_encode($params['opts']); }
        yield $params['k'] ?? 'none';
    }
}
$p = ['opts' => ['flags' => 1, 'x' => 2], 'k' => 'v'];
foreach ((new D)->pre($p) as $s) { echo $s, "\n"; }
echo json_encode($p), "\n";
