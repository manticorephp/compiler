<?php
// Wrong-output round 2 (stdlib.md §22): array truthiness of an emptied buffer, widening stores, delayed key fetch,
// probed property chains, is_subclass_of, class_alias, null object foreach, hooks through mixed, method_exists of names.
// @nbe-openssl

function drain(int $n): string
{
    $a = [];
    for ($i = 0; $i < $n; $i++) { $a[] = $i; }
    $out = '';
    while ($a) { $out .= array_shift($a); }
    $b = [1];
    unset($b[0]);
    return $out . ($a ? 'T' : 'F') . (!$a ? 'e' : 'n') . ((bool)$b ? 'T' : 'F') . (empty($b) ? 'e' : 'n');
}
echo drain(3), "\n";

function unshiftStr(array $a) { array_unshift($a, "u"); return $a; }
echo json_encode(unshiftStr([1, 2])), "\n";
$r = range(1, 3); array_unshift($r, 0); var_dump($r[1] + $r[3]);

enum E { case A; case B; public function label(): string { return strtolower($this->name); } }
function addX(array $a) { $a[] = "x"; return $a; }
var_dump(addX([E::A, E::B])[1] === E::B);
print_r(get_class_methods(E::A));

class H {
    public array $a = ['k' => 'old'];
    public function key(): string { $this->a = ['k' => 'new']; return 'k'; }
    public function via(): string { return $this->a[$this->key()] ?? 'miss'; }
}
echo (new H())->via(), "\n";

final class W { public array $l = ['k' => 1]; }
$m = ['a' => new W, 'x' => null];
var_dump(isset($m['x']->l['k']), isset($m['a']->l['k']), $m['zz']->l['k'] ?? 'dflt');

interface Speaker {}
class Animal {}
class Dog extends Animal implements Speaker {}
var_dump(is_subclass_of(new Dog(), 'Speaker'), is_subclass_of(new Dog(), 'Animal'), is_subclass_of(new Animal(), 'Animal'));

class Original { public function hi(): string { return 'hi'; } }
var_dump(class_alias('Original', 'AliasName'), class_exists('AliasName'));

function walk(?ArrayObject $it): void { foreach ($it as $v) { echo $v; } echo "walked\n"; }
try { walk(null); } catch (TypeError $t) { echo $t->getMessage(), "\n"; }
walk(new ArrayObject([1, 2]));

final class Hk { public string $s { get => str_repeat('x', 20000) . '!'; } }
final class Pl { public string $s = 'p'; }
function viaMixed(mixed $o): int { return strlen($o->s); }
echo viaMixed(new Hk()) + viaMixed(new Hk()) + viaMixed(new Pl()), "\n";

function me(mixed $v): string { try { return method_exists($v, 'hi') ? 'Y' : 'N'; } catch (TypeError $e) { return $e->getMessage(); } }
echo me('original'), me('Dog'), me(new Original()), "\n", me(5), "\n";


$n = explode(',', 'max,sprintf,Substr,count');
echo $n[0](1, 5, 3), ' ', $n[1]('%s-%d', 'a', 2), ' ', $n[2]('hello', 1, 3), ' ', $n[3]([[1, 2], [3]], 1), "\n";
var_dump((array)m(new DateTimeImmutable('2024-03-04 05:06:07', new DateTimeZone('UTC'))));
function m(mixed $v): mixed { return $v; }
