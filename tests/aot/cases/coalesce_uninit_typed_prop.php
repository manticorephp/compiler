<?php
// `??=` / `??` over typed properties no constructor initialized: unset reads as not set, no Error
class HS { public function __construct(public array $h = []) {} }
class Node { public ?Node $next; public int $v = 1; }
class App {
    private HS $helperSet;
    private ?HS $other;
    private ?int $n;
    private string $s;
    private array $arr;
    public Node $head;
    public function getHelperSet(): HS { return $this->helperSet ??= new HS(['a']); }
    public function getOther(): ?HS { return $this->other ??= null; }
    public function n(): int { return $this->n ?? 7; }
    public function s(): string { return $this->s ?? 'dflt'; }
    public function arr(): array { return $this->arr ?? ['x']; }
    public function has(): bool { return isset($this->helperSet); }
}
$a = new App;
var_dump($a->has(), $a->getHelperSet()->h, $a->getHelperSet() === $a->getHelperSet(), $a->getOther(), $a->has());
var_dump($a->n(), $a->s(), $a->arr());
var_dump(($a->head ?? null) === null);
$a->head = new Node;
var_dump($a->head->next ?? 'no next', $a->head->v);
