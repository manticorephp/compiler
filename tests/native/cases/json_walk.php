<?php
// the native json_encode walker (JsonRuntime): every arm against php, objects, flags, errors, denormal cells
class P { public $x = 1; public $y = "a\"b"; }
$a = [1, -2, 3.5, true, false, null, "plain", "esc\"q/\n", "üñí", [], ["k" => 1, "l" => [1,2]], [3 => 'x'], [0 => 'a', 1 => 'b'], new P, PHP_INT_MAX, PHP_INT_MIN, 1e100, 0.1, -0.0, [[[[1]]]]];
echo json_encode($a), "\n";
echo json_encode($a, JSON_PRETTY_PRINT), "\n";
echo json_encode($a, JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
echo json_encode($a, JSON_HEX_TAG | JSON_PRESERVE_ZERO_FRACTION), "\n";
echo json_encode(["a" => "\xff"]), "|", json_last_error(), "\n";
echo var_export(json_encode(["a" => NAN]), true), "|", json_last_error(), "\n";
$ints = range(1, 20); $strs = array_map(fn($i) => "s$i", $ints); $fl = array_map(fn($i) => $i / 3, $ints);
echo json_encode([$ints, $strs, $fl, ['a' => $ints]]), "\n";
$r = [1, 2]; $r[] = &$r[0]; echo json_encode($r), "\n";
$h = ['a' => 1, 'b' => 2]; unset($h['a']); echo json_encode($h), json_encode([5 => 1, 6 => 2]), "\n";
$l = [1, 2, 3]; unset($l[1]); echo json_encode($l), json_encode(array_values($l)), "\n";
class J implements JsonSerializable { function jsonSerialize(): mixed { throw new Exception("boom"); } }
try { echo json_encode([1, [new J]]); } catch (Exception $e) { echo "caught ", $e->getMessage(), "\n"; }
$deep = 1; for ($i = 0; $i < 40; $i++) { $deep = [$deep]; } echo strlen(json_encode($deep)), "\n";
var_dump(json_encode($deep, 0, 20));
class Q { public $a = 1; protected $b = 2; private $c = 3; public $d = [1, "x"]; public ?Q $n = null; }
class R implements JsonSerializable { function __construct(public $v) {} function jsonSerialize(): mixed { return $this->v; } }
class S implements JsonSerializable { public $z = 5; function jsonSerialize(): mixed { return $this; } }
enum E: string { case A = 'aa'; }
enum U { case X; }
$q = new Q; $q->n = new Q; $o = new stdClass; $o->{'0'} = 'zero'; $o->{'k k'} = "v\xff";
echo json_encode([$q, new R([1, 2]), new R("s"), new R(new R(3)), new S, E::A, $o, (object)[], [new Q]]), "|", json_last_error(), "\n";
echo json_encode([$q], JSON_PRETTY_PRINT), "\n";
echo var_export(json_encode([U::X]), true), json_last_error(), "\n";
class T { public int $id = 7; public string $name = "n"; public float $p = 1.25; public bool $ok = true; }
$ts = []; for ($i = 0; $i < 3; $i++) { $ts[] = new T; } echo json_encode($ts), "\n";
echo json_encode([[1 => 1, 0 => 0], ["a" => 1, 5 => 2], [-1 => 'm']]), "\n";
$dn = unpack("d", hex2bin("fe37337c02180000"))[1]; $dn2 = unpack("d", hex2bin("ff00000000000000"))[1];
echo json_encode([$dn, "x", $dn2]), json_encode([$dn, 1.5, $dn2]), json_encode(['a' => $dn]), "\n";
class V { private $a = 1; protected $b = 2; }
#[AllowDynamicProperties] class W { private $a = 1; public $z = 3; protected $b = 2; public $y = [true]; }
class H { public int $x = 2; public int $dbl { get => $this->x * 2; } }
$w = new W; $w->dyn = 'd';
echo json_encode([new V, $w, new H, (object)['0' => 'a', '1' => 'b']]), "\n", json_encode([new V, $w], JSON_PRETTY_PRINT), "\n";
