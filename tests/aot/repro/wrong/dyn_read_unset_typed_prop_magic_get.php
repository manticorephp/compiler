<?php
// $o->$name of a typed property unset in the constructor does not call __get (lazy-init pattern)
// issue: #953
class Lazy {
    public int $typed;
    public function __construct() { unset($this->typed); }
    public function __get(string $n): mixed { return 42; }
}
function rd(object $o, string $p): string { try { return var_export($o->$p, true); } catch (\Error $e) { return $e->getMessage(); } }
echo rd(new Lazy(), 'typed'), "\n";
