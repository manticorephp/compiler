<?php
final class FM { public ?bool $nullable = true; }
final class CM {
    /** @return FM|false */
    public function get(string $n) { return new FM(); }
    public function isNullable(string $n): bool {
        $m = $this->get($n);
        return $m !== false && isset($m->nullable) && $m->nullable;
    }
    public function same(string $n): bool { $m = $this->get($n); return $m === false; }
}
$c = new CM();
var_dump($c->isNullable('a'), $c->same('a'));
