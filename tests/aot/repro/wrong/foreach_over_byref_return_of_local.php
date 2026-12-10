<?php
// foreach over a by-reference-returning method call (LLVM backend) throws TypeError "float given"
// issue: #916
class U {
    private array $sets = [];
    public function put(int $oid, array $cs): void { $this->sets[$oid] = $cs; }
    public function & get(int $oid): array {
        $data = [];
        if (! isset($this->sets[$oid])) {
            return $data;
        }
        return $this->sets[$oid];
    }
}
$u = new U;
$u->put(1, ['a' => [null, 'T'], 'b' => [null, 5]]);
foreach ($u->get(1) as $f => $c) { echo $f, "\n"; }
foreach ($u->get(2) as $f => $c) { echo $f, "\n"; }
echo "done\n";
