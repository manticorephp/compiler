<?php
final class C {
    public function __construct(private ?string $value = null) {}
    public function getValue(): ?string { return $this->value; }
    public function s1(): string { if ('' === (string) $this->getValue()) { return 'deleted'; } return 'kept'; }
    public function s2(): string { $x = (string) $this->getValue(); return $x === '' ? 'deleted' : 'kept'; }
    public function s3(): string { return (string) $this->getValue() === '' ? 'deleted' : 'kept'; }
    public function s4(): int { return strlen((string) $this->getValue()); }
    public function s5(): string { return rawurlencode((string) $this->getValue()); }
}
$c = new C;
echo $c->s1(), $c->s2(), $c->s3(), $c->s4(), '[', $c->s5(), "]\n";
