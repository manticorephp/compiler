<?php
// A private method called from its class is not replaced by a same-named method of a subclass.
abstract class B {
    public function run(): string { return $this->go() . '|' . static::class . $this->sh(); }
    private function upd(int $i): void { echo "B$i\n"; }
    public function go(): string { $this->upd(1); return static::make(); }
    private static function make(): string { return 'Bm'; }
    private function sh() { return 'Bsh'; }
}
final class C extends B {
    private function upd(string $x): array { return [$x]; }
    public function mine(): array { return $this->upd('c'); }
}
final class D extends B { public function sh(): int { return 7; } }
$c = new C; echo $c->run(), "\n"; var_dump($c->mine());
$d = new D; echo $d->run(), "\n";
