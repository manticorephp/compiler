<?php
final class Stmt {
    private string $types;
    private array $vals = [];
    public function __construct(int $n) { $this->types = str_repeat('s', $n); }
    public function bind(int $param, string $t): void {
        $this->types[$param - 1] = $t;
        $this->vals[$param] = $t;
    }
    public function types(): string { return $this->types; }
}
$s = new Stmt(3);
$s->bind(2, 'i');
$s->bind(3, 'b');
$copy = $s->types();
$s->bind(1, 'x');
echo $s->types(), ' ', $copy, "\n";
try { $s->bind(9, 'z'); echo $s->types(), "\n"; } catch (\Throwable $e) { echo get_class($e), "\n"; }
