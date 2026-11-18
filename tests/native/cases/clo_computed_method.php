<?php
// A method named only by a computed string ([$o, "get" . $f]): every method of the instantiated classes is in table 1.
final class Getter
{
    public function __construct(private string $name, private int $age) {}
    public function getName(): string { return $this->name; }
    public function getAge(): int { return $this->age; }
    public static function make(string $n): self { return new self($n, 1); }
}
$g = new Getter("ann", 30);
foreach (['Name', 'Age'] as $f) {
    $cb = [$g, 'get' . $f];
    echo $f, "=", $cb(), " ", is_callable($cb) ? "callable" : "no", "\n";
    echo call_user_func([$g, 'get' . $f]), "\n";
}
$m = 'get' . 'Missing';
try {
    [$g, $m]();
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
