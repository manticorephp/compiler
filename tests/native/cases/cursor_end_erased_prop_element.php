<?php
// end()/reset()/next() on an element of an untyped array property under a mixed key: the element is a cell
final class Stack {
    /** @var array */
    private array $st = [];
    public function push(array $o, int $d): int {
        $k = $o['id'];
        if (!isset($this->st[$k])) {
            $this->st[$k] = [];
            $s = ['a' => 1];
        } else {
            $s = end($this->st[$k]);
        }
        $this->st[$k][] = $s + ['d' => $d];
        $n = $d < 2 ? $this->push($o, $d + 1) : 0;
        $first = reset($this->st[$k]);
        array_pop($this->st[$k]);
        if ($d === 0) { unset($this->st[$k]); }
        return $n + count($s) + count($first);
    }
}
$r = new Stack;
echo $r->push(['id' => 'x', 'z' => [1]], 0), "\n";
echo $r->push(['id' => 'x'], 0), "\n";
