<?php
enum Df { case N; case D; case X; }
final class E {
    public Df $d = Df::D;
    public function create(): array {
        $options = ['a' => 1];
        return array_merge($options, match ($this->d) {
            Df::N => [],
            Df::D => ['deferrable' => true],
            Df::X => ['deferrable' => true, 'deferred' => true],
        });
    }
}
echo json_encode((new E)->create()), "\n";
