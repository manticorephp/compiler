<?php
class Def {
    private array $b = ['x' => 1];
    public function getBindings(): array { return $this->b; }
    public function setBindings(array $b): static { $this->b = $b; return $this; }
}
function run(object $p): void {
    foreach (['Bindings'] as $key) {
        $v = $p->{'get' . $key}();
        echo $key, ':', json_encode($v), "\n";
        $q = $p->{'set' . $key}(['y' => 2]);
        echo get_class($q), json_encode($q->getBindings()), "\n";
    }
}
echo Def::class, "\n";
run(new Def);
