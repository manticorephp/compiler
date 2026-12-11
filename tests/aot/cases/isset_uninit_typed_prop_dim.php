<?php
// isset() over an element of a typed property that is still uninitialized is false, never an Error
class V {
    private \SplObjectStorage $g;
    private array $a;
    private ?array $n;
    private ?\ArrayObject $o;
    function t($k) { return isset($this->g[$k]); }
    function u($k) { return isset($this->a[$k]); }
    function w($k) { return isset($this->n[$k]); }
    function x($k) { return $this->a[$k] ?? 'd'; }
    function y($k) { return isset($this->o[$k]); }
    function init() { $this->g = new \SplObjectStorage(); $this->g[$this] = 1; $this->a = [1 => 2]; $this->n = [1 => 2]; }
}
$v = new V;
$o = new stdClass;
foreach (['u', 'w', 'x', 't', 'y'] as $m) {
    try { var_dump($v->$m($m === 't' ? $o : 1)); } catch (Error $e) { echo $m, ': ', $e->getMessage(), "\n"; }
}
$v->init();
var_dump($v->t($v), $v->t($o), $v->u(1), $v->w(1), $v->x(1));
