<?php
// `$o->$name` read / isset / store over lazy ghosts through the property-name table: a clear slot runs the
// initializer first (a read always, isset and store too), a set one does not (an untyped slot of a ghost reads without it: ClassTable::grantInitMaps)
// @nbe-ptab-all
// @nbe-rounds
class Box { public int $n; public ?string $s; public $plain = 'p'; public string $d = 'dflt'; }
class Kid extends Box { public array $a; }
function rd(mixed $o, string $p): string { try { return var_export($o->$p, true); } catch (\Error $e) { return $e->getMessage(); } }
function has(mixed $o, string $p): string { return isset($o->$p) ? 'Y' : 'N'; }
function st(mixed $o, string $p, mixed $v): void { $o->$p = $v; }
$mk = fn(string $c) => (new ReflectionClass($c))->newLazyGhost(function (Box $o) use ($c) { echo "init $c\n"; $o->n = 7; $o->s = null; if ($o instanceof Kid) { $o->a = [1]; } });
$g = $mk(Box::class);
echo rd($g, 'n'), ' ', rd($g, 's'), ' ', rd($g, 'd'), ' ', rd($g, 'plain'), "\n";
$h = $mk(Kid::class);
echo has($h, 's'), ' ', has($h, 'a'), ' ', rd($h, 'a'), "\n";
$i = $mk(Kid::class);
st($i, 'n', '42');
echo rd($i, 'n'), ' ', rd($i, 'a'), "\n";
$plain = new Kid();
echo rd($plain, 'n'), ' ', has($plain, 'n'), "\n";
st($plain, 'n', 3);
echo rd($plain, 'n'), "\n";
