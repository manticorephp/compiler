<?php
// An optional-key docblock shape over a cell array keeps its values (issue #910).
interface Mapper { public function complete(array $m): array; }
final class M implements Mapper { public function complete(array $m): array { $m['extra'] = 1; return $m; } }
final class C {
    public function __construct(private Mapper $mapper) {}
    /**
     * @param array{fieldName: string, type?: string} $m
     * @return array{fieldName: string, type?: string}
     */
    private function typed(array $m): array { return $this->mapper->complete($m); }
    public function run(array $m): array { return $this->typed($m); }
}
$c = new C(new M());
$r = $c->run(['fieldName' => 'id', 'id' => true, 'n' => 3]);
foreach ($r as $k => $v) { echo $k, ': '; var_dump($v); }
