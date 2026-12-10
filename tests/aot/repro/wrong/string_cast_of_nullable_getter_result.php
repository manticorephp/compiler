<?php
// (string) of a ?string getter that returns null leaves null: `"" === (string)$o->get()` is false and strlen() throws.
// issue: #911
final class C { public function __construct(private ?string $value = null) {} public function getValue(): ?string { return $this->value; } }
$c = new C;
var_dump("" === (string) $c->getValue());
echo strlen((string) $c->getValue()), "
";
