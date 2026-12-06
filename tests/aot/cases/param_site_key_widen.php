<?php
// A bare array param refined to a vec early gets the cell key channel when its call site later hands it string keys (a T[] getter re-keyed by NarrowReturns).
class Child { public function __construct(public string $n) {} }
class Def {
    private array $instanceof = [];
    /** @param Child[] $instanceof */
    public function setIC(array $instanceof): static { $this->instanceof = $instanceof; return $this; }
    /** @return Child[] */
    public function getIC(): array { return $this->instanceof; }
}
final class Pass {
    public function process(Def $d, array $auto): void {
        $ic = $d->getIC();
        if (!$ic && !$auto) { return; }
        $merged = $this->merge($auto, $ic);
        foreach ($merged as $k => $v) { echo $k, ' => ', count($v), "\n"; }
    }
    private function merge(array $auto, array $ic): array {
        $conds = array_map(static fn ($c) => [$c], $auto);
        foreach ($ic as $iface => $def) {
            echo "iface ", $iface, "\n";
            if (!isset($auto[$iface])) { $conds[$iface] = []; }
            $conds[$iface][] = $def;
        }
        return $conds;
    }
}
function autoconf(Def $value, string $name): void {
    $instanceof = $value->getIC();
    if (!isset($instanceof[$name])) {
        $instanceof[$name] = new Child($name . '?');
        $value->setIC($instanceof);
    }
}
$d = new Def;
autoconf($d, 'App\Controller\Home');
(new Pass)->process($d, ['Some\Iface' => new Child('x')]);
