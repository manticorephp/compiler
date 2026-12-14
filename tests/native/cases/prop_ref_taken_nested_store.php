<?php
interface HI { public function getName(): string; }
final class H implements HI { public function __construct(private string $n) {} public function getName(): string { return $this->n; } }
final class Hs {
    /** @var array<string, HI[]> */
    private array $headers = [];
    public function add(HI $h): void {
        $name = strtolower($h->getName());
        $this->headers[$name][] = $h;
    }
    public function __clone() {
        foreach ($this->headers as $name => $collection) {
            foreach ($collection as $i => $header) { $this->headers[$name][$i] = clone $header; }
        }
    }
    public function names(): array { return array_keys($this->headers); }
    public function sortAll(): void { $r = &$this->headers; ksort($r); }
}
$x = new Hs; $x->add(new H("B")); $x->add(new H("A")); $x->add(new H("A"));
$y = clone $x; $y->add(new H("C")); $y->sortAll();
echo implode(",", $x->names()), "|", implode(",", $y->names()), "\n";
final class Hu {
    /** @var array<string, string[][]> */
    public array $m = [];
    public function put(string $k, string $v): void { $this->m[$k][0][] = $v; $this->m[$k][1][2] = $v . '!'; }
    public function drop(string $k): void { unset($this->m[$k][0][0]); }
    public function grab(): array { $r = &$this->m; return $r; }
}
$u = new Hu; $u->put('a', 'x'); $u->put('a', 'y'); $u->drop('a'); $g = $u->grab();
echo json_encode($u->m), count($g), "\n";
