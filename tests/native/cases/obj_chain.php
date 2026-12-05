<?php
// Objects inside object properties: a linked list built, walked, shared and dropped; nullable slots.
final class Node
{
    public function __construct(public int $v, public ?Node $next = null, public string $tag = "") {}
}

final class Stack
{
    private ?Node $top = null;
    public int $size = 0;

    public function push(int $v): void
    {
        $this->top = new Node($v, $this->top, "n" . $v);
        $this->size++;
    }

    public function pop(): int
    {
        $t = $this->top;
        if ($t === null) {
            return -1;
        }
        $this->top = $t->next;
        $this->size--;
        return $t->v;
    }

    public function sum(): int
    {
        $s = 0;
        $n = $this->top;
        while ($n !== null) {
            $s += $n->v;
            $n = $n->next;
        }
        return $s;
    }

    public function peekTag(): string { return $this->top === null ? "none" : $this->top->tag; }
}

$st = new Stack();
for ($i = 1; $i <= 10; $i++) {
    $st->push($i * $i);
}
echo $st->size, " ", $st->sum(), " ", $st->peekTag(), "\n";
echo $st->pop(), " ", $st->pop(), " ", $st->size, " ", $st->sum(), "\n";
$n = new Node(1);
$n->next = new Node(2, new Node(3));
$keep = $n->next->next;
$n->next = null;
echo $keep->v, " ", $n->next === null ? "cut" : "kept", "\n";
while ($st->pop() >= 0) {
}
echo $st->size, " ", $st->peekTag(), "\n";
