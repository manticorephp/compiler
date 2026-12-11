<?php
// A call result bound to a by-ref parameter the callee keeps: php binds the temporary (a Notice); the box owns the temp, the kept reference shares it.
class Args {
    public array $set;
    public int $n = 0;
    public string $s = '';
    public ?object $o = null;
    function __construct(array &$set) { $this->set = &$set; }
    function keepInt(int &$n) { $this->n = &$n; }
    function keepStr(string &$s) { $this->s = &$s; }
    function keepObj(object &$o) { $this->o = &$o; }
    function peek(array &$set) { $set['a'][] = 9; }
}
class Src {
    public array $props = ['p' => [7]];
    function changeSet(): array { return ['a' => [1, 2]]; }
    function num(): int { return 41; }
    function str(): string { return 'x' . 'y'; }
    function obj(): object { return new ArrayObject([1]); }
}
$u = new Src;
$a = new Args($u->changeSet());
$a->set['b'] = 3;
echo json_encode($a->set), "\n";
$a->keepInt($u->num());
$a->n++;
echo $a->n, "\n";
$a->keepStr($u->str());
$a->s .= 'z';
echo $a->s, "\n";
$a->keepObj($u->obj());
echo count($a->o), "\n";
for ($i = 0; $i < 3; $i++) {
    $b = new Args($u->changeSet());
    $b->set[] = $i;
    echo json_encode($b->set), "\n";
}
$c = new Args($u->props['p']);
$c->set[] = 8;
echo json_encode($u->props), json_encode($c->set), "\n";
$a->peek($u->changeSet());
echo json_encode($a->set), "\n";
function inc(int &$n) { $n++; return $n; }
function app(array &$a, string &$s) { $a['a'][] = strlen($s); $s .= '!'; return count($a['a']) . $s; }
echo inc($u->num()), "\n";
echo app($u->changeSet(), $u->str()), "\n";
echo json_encode(array_pop($u->changeSet())), "\n";
