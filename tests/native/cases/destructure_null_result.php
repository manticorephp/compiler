<?php
final class M { public function __construct(public string $n) {} }
final class R {
    private function mut(string $p): ?array { return $p === 'x' ? [new M('x'), 2] : null; }
    public function w(string $p): bool {
        [$m] = $this->mut($p);
        if (null !== $m) { return true; }
        [$m, $n] = $this->mut($p . 'y');
        return null !== $m || null !== $n;
    }
}
$r = new R;
var_dump($r->w('x'), $r->w('y'));
final class C {
    private function exp(string $sql, array $params, array $types): array { return [$sql . '!', $params, $types]; }
    public function run(string $sql, array $params, array $types = []): string {
        if (count($params) > 0) {
            [$sql, $params, $types] = $this->exp($sql, $params, $types);
        }
        return $sql;
    }
}
echo (new C)->run('select', [1]), "\n";
