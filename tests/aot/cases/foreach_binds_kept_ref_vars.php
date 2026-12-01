<?php
// a variable a callee keeps by reference (PDOStatement::bindParam shape), then bound by a foreach as key and value
final class Stmt {
    /** @var array<string, mixed> */
    private array $b = [];
    public function bindParam(string $k, mixed &$var): bool { $this->b[$k] = &$var; return true; }
    public function execute(): void { foreach ($this->b as $k => $v) { echo $k, '=', var_export($v, true), ' '; } echo "\n"; }
}
function save(array $values): void {
    $s = new Stmt();
    $s->bindParam(':id', $id);
    $s->bindParam(':data', $data);
    foreach ($values as $id => $data) {
        $s->execute();
    }
}
save(['a' => 'x', 'b' => 'y', 7 => 'z']);
