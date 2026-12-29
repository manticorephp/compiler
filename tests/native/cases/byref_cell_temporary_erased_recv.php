<?php
class Y { public static function parse(string $v, int $f = 0, array &$refs = []): mixed { $refs[] = $v; return $refs; } }
class F { public function parse(P $p, string $e, T $t): string { return $e . $t->n; } }
class T { public function __construct(public string $n) {} }
class P {
    private $m = [];
    public function __construct() { $this->m = ['c' => new T('tok'), 'o' => new F, 'y' => new Y, 'a' => [1, 2]]; }
    public function cur() { return $this->m['c']; }
    public function op($k) { return $this->m[$k]; }
    public function arr() { return $this->m['a']; }
    public function run(): void {
        $op = $this->op('o');
        echo $op->parse($this, 'x', $this->cur()), "\n";
        $y = $this->op('y');
        echo json_encode(@$y->parse('v', 1, $this->arr())), json_encode($this->m['a']), "\n";
        try { @$y->parse('v', 1, $this->cur()); echo "no\n"; }
        catch (TypeError $e) { echo substr($e->getMessage(), 0, 66), "\n"; }
    }
}
(new P)->run();
