<?php
// a class named `__X` (twig's `__TwigTemplate_…`): its methods share the cell call helpers like any class
interface Ext {}
class E1 implements Ext { public function esc($v, $m = 'html') { return "e1$v"; } public function tr($k) { return "t1$k"; } }
class E2 implements Ext { public function esc($v, $m = 'html') { return "e2$v"; } public function tr($k) { return "t2$k"; } }
class Env { public array $rt = []; public function get(string $c) { return $this->rt[$c]; } }
class __Tpl_abc {
    public array $ext = []; public Env $env;
    public function body(array $ctx): iterable {
        yield "<a>";
        yield $this->env->get("A")->esc($this->ext["T"]->tr("menu"), "html");
        yield $this->env->get("B")->esc($ctx["x"]);
        yield from [];
    }
}
$e = new Env; $e->rt = ["A" => new E1, "B" => new E2];
$t = new __Tpl_abc; $t->env = $e; $t->ext = ["T" => new E2];
foreach ($t->body(["x" => 7]) as $s) { echo $s, "\n"; }
