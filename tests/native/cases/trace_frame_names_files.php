<?php
// trace frames: php's names (closures, a specialised internal callee) and each frame's own file (internal frames none)
namespace App;
interface Runner { public function run(int $n): int; }
abstract class Base implements Runner {
    public function run(int $n): int { return $this->step($n); }
    abstract protected function step(int $n): int;
}
final class Impl extends Base {
    protected function step(int $n): int { return self::boom($n); }
    public static function boom(int $n): int { return array_sum(array_map(function ($x) { throw new \RuntimeException("x$x"); }, [$n])); }
}
function call(Runner $r): int { return $r->run(3); }
try { call(new Impl()); } catch (\Exception $e) {
    echo basename($e->getFile()), ':', $e->getLine(), "\n";
    foreach ($e->getTrace() as $i => $f) {
        echo $i, ' ', isset($f['file']) ? basename($f['file']) : '-', ':', $f['line'] ?? '-', ' ', $f['class'] ?? '', $f['type'] ?? '', $f['function'], "\n";
    }
    echo preg_replace(['~^(#\d+ )\S*/~m', '~\((?:[^()]|\([^()]*\))*\)$~m'], ['$1', '()'], $e->getTraceAsString()), "\n";
}
