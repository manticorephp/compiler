<?php
// a docblock class element claim handed other values at an erased site: php ignores the docblock and runs the body
class Ty { public function __construct(public string $n) {} }
class Q {
    /** @return mixed[] tuple of (value, type) */
    private function pm(array $m): array {
        $p = []; $types = [];
        foreach ($m as $k => $v) { $p[] = $v; $types[] = is_int($v) ? new Ty('i') : 'string'; }
        return [$p, $types];
    }
    public function run(array $m) {
        [$p, $types] = $this->pm($m);
        $this->evict('ex', $p, $types, ['c' => 1]);
        return count($types);
    }
    /**
     * @param array<string,mixed> $p
     * @param array<string,Ty>    $types
     * @param array<string,mixed> $c
     */
    private function evict(string $e, array $p, array $types, array $c): void {
        if (count($c) === 0) { return; }
        echo $e, count($p), count($types), is_string($types[0] ?? null) ? 'S' : 'O', "\n";
    }
}
echo (new Q)->run(['x', 2]), "\n"; echo (new Q)->run([3]), "\n";
