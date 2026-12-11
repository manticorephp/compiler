<?php
class Base {
    public function __construct(private string $n, private ?string $description = null, private array $aliases = []) {}
    public function d(): string { return $this->description ?? ''; }
}
function mk(string $n, array $aliases): Base {
    return new class($n, $aliases) extends Base {
        public function __construct(string $n, array $aliases = []) {
            parent::__construct($n, $aliases);
        }
    };
}
try { echo mk('x', ['a'])->d(), "\n"; } catch (\TypeError $e) { echo "TypeError\n"; }
