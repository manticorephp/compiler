<?php
// foreach over a by-ref returning method whose phpstan-return element is a shape|object union segfaults the LLVM backend
// issue: #919
class U {
    /** @var array<int, array<string, array{mixed, mixed}>> */
    private array $sets = [];
    public function fill(object $e, array $actual): void {
        $oid = spl_object_id($e);
        $cs = [];
        foreach ($actual as $k => $v) { $cs[$k] = $v instanceof stdClass ? $v : [null, $v]; }
        $this->sets[$oid] = $cs;
    }
    /**
     * @return mixed[][]
     * @phpstan-return array<string, array{mixed, mixed}|\stdClass>
     */
    public function & get(object $e): array {
        $oid = spl_object_id($e);
        $data = [];
        if (! isset($this->sets[$oid])) { return $data; }
        return $this->sets[$oid];
    }
}
class P {
    public function __construct(private U $u, private array $cols = []) {}
    public function run(object $e): array {
        $result = [];
        $uow = $this->u;
        foreach ($uow->get($e) as $field => $change) {
            $newVal = (is_array($change) ? $change[1] : $change);
            $result['t'][$field] = $newVal;
        }
        return $result;
    }
}
$u = new U; $e = new stdClass; $e2 = new stdClass;
$u->fill($e, ['title' => 'x', 'n' => 5, 'o' => new stdClass]);
$p = new P($u);
var_dump(count($p->run($e)['t']), count($p->run($e2)));
