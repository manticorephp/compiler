<?php
class BN {
    public string $name;
    public function __construct(?string $name, protected string $sep = '.') {
        if (str_contains($name = (string) $name, $sep)) { throw new \InvalidArgumentException('bad'); }
        $this->name = $name;
    }
}
class SN extends BN {
    public function __construct(?string $name, ?object $parent = null) { parent::__construct($name, $parent === null ? '.' : '/'); }
}
var_dump((new BN(null))->name, (new BN('ab'))->name, (new SN(null))->name);
