<?php
// References to dynamic properties that outlive the call: by-ref packs, `[&$o->a]`, `$r = &$o->a`, a kept parameter.
class Bind
{
    public array $v = [];
    public function bind(string $t, mixed &...$vars): bool { $this->v = []; foreach ($vars as $k => &$x) { $this->v[] = &$x; } return true; }
    public function ex(): string { return json_encode($this->v); }
}
class Keep { public $r; public function __construct(mixed &$x) { $this->r = &$x; } }
#[AllowDynamicProperties]
class Dyn { public int $n = 1; }
class Wrap { public stdClass $o; public function __construct() { $this->o = new stdClass(); $this->o->z = 1; } }
$s = new Bind();
$o = new stdClass(); $o->a = 400; $o->b = 'obj';
var_dump($s->bind('is', $o->a, $o->b));
$o->a = 401;
echo $s->ex(), "\n";
$s->v[1] = 'back';
echo $o->b, ' ', json_encode($o), "\n";
$l = [&$o->a, &$o->fresh];
$l[0]++; $l[1] = 'new';
echo json_encode($o), "\n";
$r = &$o->a; $r = [1]; $r[] = 2;
echo json_encode($o), ' ', $s->ex(), "\n";
unset($r);
$d = new Dyn(); $d->x = 'dyn';
$k = new Keep($d->x); $k->r .= '!';
echo $d->x, "\n";
$w = new Wrap(); $s->bind('i', $w->o->z); $w->o->z = 9;
echo $s->ex(), "\n";
function f(): string { $o = new stdClass(); $o->p = 'x' . rand(1, 1); $b = new Bind(); $b->bind('s', $o->p); $o->p .= 'y'; return $b->ex(); }
echo f(), "\n";
for ($i = 0, $m = 0; $i < 20000; $i++) { f(); if ($i === 1000) { $m = memory_get_usage(); } }
echo memory_get_usage() - $m < 100000 ? 'flat' : 'leak', "\n";
$n = null;
try { $s->bind('i', $n->q); } catch (Error $e) { echo $e->getMessage(), "\n"; }
