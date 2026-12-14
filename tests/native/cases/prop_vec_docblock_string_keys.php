<?php
interface HI { public function getName(): string; }
final class H implements HI { public function __construct(private string $n) {} public function getName(): string { return $this->n; } }
final class Hs {
    /** @var HI[][] */
    private array $headers = [];
    public function add(HI $h): static {
        $name = strtolower($h->getName());
        if (isset($this->headers[$name]) && \count($this->headers[$name]) > 1) { throw new LogicException('dup'); }
        $this->headers[$name][] = $h;
        return $this;
    }
    public function __clone() {
        foreach ($this->headers as $name => $collection) {
            foreach ($collection as $i => $header) { $this->headers[$name][$i] = clone $header; }
        }
    }
    public function n(): int { return count($this->headers); }
}
$a = (new Hs)->add(new H('A'))->add(new H('b'))->add(new H('a'));
$b = clone $a;
echo $a->n(), $b->n(), "\n";
