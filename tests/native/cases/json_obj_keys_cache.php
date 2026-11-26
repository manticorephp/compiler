<?php
// json_encode of objects through the per-class escaped-key cache: unset / dynamic / non-public props, nesting, cycles, flags
#[AllowDynamicProperties]
class P { public int $id = 1; public string $name = "n/a"; public ?P $kid = null; public float $f = 0.5; }
class Q { public $a = 1; protected $b = 2; private $c = 3; }
class U { public $ключ = "в"; public $s = "a/b"; }
class J implements JsonSerializable { public function __construct(public int $x) {} public function jsonSerialize(): mixed { return ['x' => $this->x * 2]; } }
$ps = [];
for ($i = 0; $i < 4; $i++) { $p = new P; $p->id = $i; $ps[] = $p; }
unset($ps[1]->name);
$ps[2]->extra = [1, 2];
$ps[3]->kid = new P;
echo json_encode($ps), "\n";
echo json_encode([new Q, new Q]), "\n";
echo json_encode([new U, new U]), "\n";
echo json_encode([new U], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
echo json_encode(new P, JSON_PRETTY_PRINT), "\n";
echo json_encode([new J(3), new J(4)]), "\n";
$c = new P; $c->kid = $c;
var_dump(json_encode($c), json_last_error_msg());
echo json_encode($c, JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
$d = new stdClass; $d->{'0'} = 'z'; $d->q = 1;
echo json_encode([$d, $d, new stdClass]), "\n";
try { json_encode($c, JSON_THROW_ON_ERROR); } catch (JsonException $e) { echo $e->getCode(), ' ', $e->getMessage(), "\n"; }
$deep = []; $x = &$deep; for ($i = 0; $i < 40; $i++) { $x['a'] = []; $x = &$x['a']; }
var_dump(strlen(json_encode($deep)), json_encode($deep, 0, 20), json_last_error());
class H { public int $real = 1; public int $virt { get { echo "[get]"; return 42; } } public int $bk = 4 { get => $this->bk * 2; } }
echo json_encode([new H, new H]), "\n";
