<?php
// unset() of undeclared properties: one the class stores dynamically, one only generated code would ever create (a no-op)
#[AllowDynamicProperties]
class Container {
    public array $services = ['a' => 1];
    public function env(): \Closure { return $this->getEnv ??= $this->getEnv(...); }
    public function getEnv(string $n): string { return 'env:' . $n; }
    public function reset(): void { $this->services = []; unset($this->getEnv, $this->getService); }
}
class Builder extends Container {}
foreach ([new Container, new Builder] as $c) {
    echo ($c->env())('x'), ' ', isset($c->getEnv) ? 'set' : 'unset', "\n";
    $c->reset();
    echo isset($c->getEnv) ? 'set' : 'unset', ' ', count($c->services), "\n";
}
