<?php
// Shared cell method-call helpers (class-tables phase A, stdlib.md §84): `$o->m(args)` over an erased receiver is one helper per
// (method, argument types, result type, scope); a call whose arguments compute is preceded by a lookup helper (php finds the method
// before it evaluates the arguments). 26 classes behind `mixed` receivers: results, argument order, __call, visibility, undefined
// methods, exceptions with their trace frames and lines, by-reference / variadic / static targets (inline) match php.
$log = [];
function lg(string $s): string { global $log; $log[] = $s; return $s; }
class M0 {
    public function get(string $k): string { return '0:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 0; }
    public function half(float $x): float { return $x / 2 + 0; }
    public function lst(array $a): array { $a[] = 0; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '0'; }
    public function side(): void { lg('side0'); }
    public function df($a, $b = 0) { return [$a, $b]; }
    public function thrower(string $m): int { throw new RuntimeException($m . '0'); }
    public function __call($n, $a) { return 'call0:' . $n . ':' . json_encode($a); }
    public static function st(int $x): int { return $x + 0; }
}
class M1 {
    public function get(string $k): string { return '1:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 1; }
    public function half(float $x): float { return $x / 2 + 1; }
    public function lst(array $a): array { $a[] = 1; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '1'; }
    public function side(): void { lg('side1'); }
    public function df($a, $b = 1) { return [$a, $b]; }
    public function thrower(string $m): int { return strlen($m) + 1; }
    protected function hid(): string { return 'pro1'; }
    public function callHid(mixed $o): string { try { return $o->hid(); } catch (Error $e) { return $e->getMessage(); } }
    public function va(int ...$xs): int { return array_sum($xs) + 1; }
    public function br(array &$a): void { $a[] = 1; }
}
class M2 {
    public function get(string $k): string { return '2:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 2; }
    public function half(float $x): float { return $x / 2 + 2; }
    public function lst(array $a): array { $a[] = 2; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '2'; }
    public function side(): void { lg('side2'); }
    public function df($a, $b = 2) { return [$a, $b]; }
    public function hid(): string { return 'pub2'; }
}
class M3 {
    public function get(string $k): string { return '3:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 3; }
    public function half(float $x): float { return $x / 2 + 3; }
    public function lst(array $a): array { $a[] = 3; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '3'; }
    public function side(): void { lg('side3'); }
    public function df($a, $b = 3) { return [$a, $b]; }
    public function thrower(string $m): int { throw new RuntimeException($m . '3'); }
}
class M4 {
    public function get(string $k): string { return '4:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 4; }
    public function half(float $x): float { return $x / 2 + 4; }
    public function lst(array $a): array { $a[] = 4; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '4'; }
    public function side(): void { lg('side4'); }
    public function df($a, $b = 4) { return [$a, $b]; }
    public function thrower(string $m): int { return strlen($m) + 4; }
    private function hid(): string { return 'hid4'; }
    public function callHid(mixed $o): string { try { return $o->hid(); } catch (Error $e) { return $e->getMessage(); } }
}
class M5 {
    public function get(string $k): string { return '5:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 5; }
    public function half(float $x): float { return $x / 2 + 5; }
    public function lst(array $a): array { $a[] = 5; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '5'; }
    public function side(): void { lg('side5'); }
    public function df($a, $b = 5) { return [$a, $b]; }
    public function __call($n, $a) { return 'call5:' . $n . ':' . json_encode($a); }
}
class M6 {
    public function get(string $k): string { return '6:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 6; }
    public function half(float $x): float { return $x / 2 + 6; }
    public function lst(array $a): array { $a[] = 6; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '6'; }
    public function side(): void { lg('side6'); }
    public function df($a, $b = 6) { return [$a, $b]; }
    public function thrower(string $m): int { throw new RuntimeException($m . '6'); }
    public function hid(): string { return 'pub6'; }
    public static function st(int $x): int { return $x + 6; }
}
class M7 {
    public function get(string $k): string { return '7:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 0; }
    public function half(float $x): float { return $x / 2 + 0; }
    public function lst(array $a): array { $a[] = 7; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '0'; }
    public function side(): void { lg('side7'); }
    public function df($a, $b = 0) { return [$a, $b]; }
    public function thrower(string $m): int { return strlen($m) + 7; }
    public function va(int ...$xs): int { return array_sum($xs) + 7; }
    public function br(array &$a): void { $a[] = 7; }
}
class M8 {
    public function get(string $k): string { return '8:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 1; }
    public function half(float $x): float { return $x / 2 + 1; }
    public function lst(array $a): array { $a[] = 8; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '1'; }
    public function side(): void { lg('side8'); }
    public function df($a, $b = 1) { return [$a, $b]; }
    private function hid(): string { return 'hid8'; }
    public function callHid(mixed $o): string { try { return $o->hid(); } catch (Error $e) { return $e->getMessage(); } }
}
class M9 {
    public function get(string $k): string { return '9:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 2; }
    public function half(float $x): float { return $x / 2 + 2; }
    public function lst(array $a): array { $a[] = 9; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '2'; }
    public function side(): void { lg('side9'); }
    public function df($a, $b = 2) { return [$a, $b]; }
    public function thrower(string $m): int { throw new RuntimeException($m . '9'); }
    protected function hid(): string { return 'pro9'; }
    public function callHid(mixed $o): string { try { return $o->hid(); } catch (Error $e) { return $e->getMessage(); } }
}
class M10 {
    public function get(string $k): string { return '10:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 3; }
    public function half(float $x): float { return $x / 2 + 3; }
    public function lst(array $a): array { $a[] = 10; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '3'; }
    public function side(): void { lg('side10'); }
    public function df($a, $b = 3) { return [$a, $b]; }
    public function thrower(string $m): int { return strlen($m) + 10; }
    public function hid(): string { return 'pub10'; }
    public function __call($n, $a) { return 'call10:' . $n . ':' . json_encode($a); }
}
class M11 {
    public function get(string $k): string { return '11:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 4; }
    public function half(float $x): float { return $x / 2 + 4; }
    public function lst(array $a): array { $a[] = 11; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '4'; }
    public function side(): void { lg('side11'); }
    public function df($a, $b = 4) { return [$a, $b]; }
}
class M12 {
    public function get(string $k): string { return '12:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 5; }
    public function half(float $x): float { return $x / 2 + 5; }
    public function lst(array $a): array { $a[] = 12; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '5'; }
    public function side(): void { lg('side12'); }
    public function df($a, $b = 5) { return [$a, $b]; }
    public function thrower(string $m): int { throw new RuntimeException($m . '12'); }
    private function hid(): string { return 'hid12'; }
    public function callHid(mixed $o): string { try { return $o->hid(); } catch (Error $e) { return $e->getMessage(); } }
    public static function st(int $x): int { return $x + 12; }
}
class M13 {
    public function get(string $k): string { return '13:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 6; }
    public function half(float $x): float { return $x / 2 + 6; }
    public function lst(array $a): array { $a[] = 13; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '6'; }
    public function side(): void { lg('side13'); }
    public function df($a, $b = 6) { return [$a, $b]; }
    public function thrower(string $m): int { return strlen($m) + 13; }
    protected function hid(): string { return 'pro13'; }
    public function callHid(mixed $o): string { try { return $o->hid(); } catch (Error $e) { return $e->getMessage(); } }
    public function va(int ...$xs): int { return array_sum($xs) + 13; }
    public function br(array &$a): void { $a[] = 13; }
}
class M14 {
    public function get(string $k): string { return '14:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 0; }
    public function half(float $x): float { return $x / 2 + 0; }
    public function lst(array $a): array { $a[] = 14; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '0'; }
    public function side(): void { lg('side14'); }
    public function df($a, $b = 0) { return [$a, $b]; }
    public function hid(): string { return 'pub14'; }
}
class M15 {
    public function get(string $k): string { return '15:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 1; }
    public function half(float $x): float { return $x / 2 + 1; }
    public function lst(array $a): array { $a[] = 15; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '1'; }
    public function side(): void { lg('side15'); }
    public function df($a, $b = 1) { return [$a, $b]; }
    public function thrower(string $m): int { throw new RuntimeException($m . '15'); }
    public function __call($n, $a) { return 'call15:' . $n . ':' . json_encode($a); }
}
class M16 {
    public function get(string $k): string { return '16:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 2; }
    public function half(float $x): float { return $x / 2 + 2; }
    public function lst(array $a): array { $a[] = 16; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '2'; }
    public function side(): void { lg('side16'); }
    public function df($a, $b = 2) { return [$a, $b]; }
    public function thrower(string $m): int { return strlen($m) + 16; }
    private function hid(): string { return 'hid16'; }
    public function callHid(mixed $o): string { try { return $o->hid(); } catch (Error $e) { return $e->getMessage(); } }
}
class M17 {
    public function get(string $k): string { return '17:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 3; }
    public function half(float $x): float { return $x / 2 + 3; }
    public function lst(array $a): array { $a[] = 17; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '3'; }
    public function side(): void { lg('side17'); }
    public function df($a, $b = 3) { return [$a, $b]; }
    protected function hid(): string { return 'pro17'; }
    public function callHid(mixed $o): string { try { return $o->hid(); } catch (Error $e) { return $e->getMessage(); } }
}
class M18 {
    public function get(string $k): string { return '18:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 4; }
    public function half(float $x): float { return $x / 2 + 4; }
    public function lst(array $a): array { $a[] = 18; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '4'; }
    public function side(): void { lg('side18'); }
    public function df($a, $b = 4) { return [$a, $b]; }
    public function thrower(string $m): int { throw new RuntimeException($m . '18'); }
    public function hid(): string { return 'pub18'; }
    public static function st(int $x): int { return $x + 18; }
}
class M19 {
    public function get(string $k): string { return '19:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 5; }
    public function half(float $x): float { return $x / 2 + 5; }
    public function lst(array $a): array { $a[] = 19; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '5'; }
    public function side(): void { lg('side19'); }
    public function df($a, $b = 5) { return [$a, $b]; }
    public function thrower(string $m): int { return strlen($m) + 19; }
    public function va(int ...$xs): int { return array_sum($xs) + 19; }
    public function br(array &$a): void { $a[] = 19; }
}
class M20 {
    public function get(string $k): string { return '20:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 6; }
    public function half(float $x): float { return $x / 2 + 6; }
    public function lst(array $a): array { $a[] = 20; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '6'; }
    public function side(): void { lg('side20'); }
    public function df($a, $b = 6) { return [$a, $b]; }
    public function __call($n, $a) { return 'call20:' . $n . ':' . json_encode($a); }
}
class M21 {
    public function get(string $k): string { return '21:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 0; }
    public function half(float $x): float { return $x / 2 + 0; }
    public function lst(array $a): array { $a[] = 21; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '0'; }
    public function side(): void { lg('side21'); }
    public function df($a, $b = 0) { return [$a, $b]; }
    public function thrower(string $m): int { throw new RuntimeException($m . '21'); }
    protected function hid(): string { return 'pro21'; }
    public function callHid(mixed $o): string { try { return $o->hid(); } catch (Error $e) { return $e->getMessage(); } }
}
class M22 {
    public function get(string $k): string { return '22:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 1; }
    public function half(float $x): float { return $x / 2 + 1; }
    public function lst(array $a): array { $a[] = 22; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '1'; }
    public function side(): void { lg('side22'); }
    public function df($a, $b = 1) { return [$a, $b]; }
    public function thrower(string $m): int { return strlen($m) + 22; }
    public function hid(): string { return 'pub22'; }
}
class M23 {
    public function get(string $k): string { return '23:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 2; }
    public function half(float $x): float { return $x / 2 + 2; }
    public function lst(array $a): array { $a[] = 23; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '2'; }
    public function side(): void { lg('side23'); }
    public function df($a, $b = 2) { return [$a, $b]; }
}
class M24 {
    public function get(string $k): string { return '24:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 3; }
    public function half(float $x): float { return $x / 2 + 3; }
    public function lst(array $a): array { $a[] = 24; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '3'; }
    public function side(): void { lg('side24'); }
    public function df($a, $b = 3) { return [$a, $b]; }
    public function thrower(string $m): int { throw new RuntimeException($m . '24'); }
    private function hid(): string { return 'hid24'; }
    public function callHid(mixed $o): string { try { return $o->hid(); } catch (Error $e) { return $e->getMessage(); } }
    public static function st(int $x): int { return $x + 24; }
}
class M25 {
    public function get(string $k): string { return '25:' . $k; }
    public function add(int $a, int $b): int { return $a + $b + 4; }
    public function half(float $x): float { return $x / 2 + 4; }
    public function lst(array $a): array { $a[] = 25; return $a; }
    public function nul(?string $s): ?string { return $s === null ? null : $s . '4'; }
    public function side(): void { lg('side25'); }
    public function df($a, $b = 4) { return [$a, $b]; }
    public function thrower(string $m): int { return strlen($m) + 25; }
    public function __call($n, $a) { return 'call25:' . $n . ':' . json_encode($a); }
    public function va(int ...$xs): int { return array_sum($xs) + 25; }
    public function br(array &$a): void { $a[] = 25; }
}
class Wrap { public function get(string $k): string { return 'wrap:' . $k; } }
class Caller {
    private function hid(): string { return 'callerhid'; }
    public function run(mixed $o): string { try { return $o->hid(); } catch (Error $e) { return $e->getMessage(); } }
}
function t1(mixed $o): string { return $o->get('a') . $o->get('b'); }
function t2(mixed $o): string { return (string)$o->add(1, 2) . '/' . $o->half(3.0) . '/' . json_encode($o->lst([1])) . '/' . json_encode($o->nul('s')) . json_encode($o->nul(null)) . '/' . $o->half(5); }
function t3(mixed $o): string { $o->side(); return json_encode($o->df(1)) . json_encode($o->df(1, 2)); }
function t4(mixed $o, int $n): string { return $o->get(lg('arg' . $n)); }
function t5(mixed $o): string { try { return (string)$o->thrower('boom'); } catch (Throwable $e) { return get_class($e) . ':' . $e->getMessage() . '@' . $e->getLine() . ':' . implode(',', array_map(fn($f) => ($f['class'] ?? '') . $f['function'] . '@' . ($f['line'] ?? '?'), $e->getTrace())); } }
function t6(mixed $o): string { try { return $o->nope(lg('nopearg')); } catch (Error $e) { return $e->getMessage() . '@' . $e->getLine(); } }
function t7(mixed $o): string { try { return $o->hid(); } catch (Error $e) { return $e->getMessage(); } }
function t8(mixed $o): string { try { return $o->add(1); } catch (Error $e) { return get_class($e) . ':' . preg_replace('~ in /.*? on line~', ' in F on line', $e->getMessage()); } }
function t9(mixed $o): string { try { return $o->va(1, 2, 3) . '/' . $o->st(4); } catch (Error $e) { return $e->getMessage(); } }
function t10(mixed $o): string { $a = [0]; try { $o->br($a); } catch (Error $e) { return $e->getMessage(); } return json_encode($a); }
function t11(mixed $o): string { return $o->get('x') . $o->get("y$o->nothing"); }
function t12(mixed $o): string { try { return $o->get('q'); } catch (Error $e) { return $e->getMessage(); } }
function t13(mixed $o): string { return $o->callHid($o); }
$objs = [];
for ($i = 0; $i < 26; $i++) { $c = "M$i"; $objs[] = new $c; }
$objs[] = new Wrap;
$objs[] = new Caller;
foreach ($objs as $n => $o) {
    echo "== $n ", get_class($o), "\n";
    foreach (['t1', 't2', 't3', 't5', 't6', 't7', 't8', 't9', 't10', 't12'] as $f) {
        if ($f === 't9' && method_exists($o, '__call')) { continue; }
        try { echo $f, ': ', $f($o), "\n"; } catch (Throwable $e) { echo $f, ' ! ', get_class($e), ': ', $e->getMessage(), "\n"; }
    }
    try { echo 't4: ', t4($o, $n), "\n"; } catch (Throwable $e) { echo 't4 ! ', $e->getMessage(), "\n"; }
}
echo implode(',', $log), "\n";
foreach ([null, 5, 'str', [1], 1.5, true] as $bad) {
    foreach (['t1', 't4', 't6'] as $f) {
        try { echo $f, ': ', $f === 't4' ? t4($bad, 0) : $f($bad), "\n"; } catch (Throwable $e) { echo $f, ' ! ', get_class($e), ': ', $e->getMessage(), '@', $e->getLine(), "\n"; }
    }
}
echo (new Caller)->run(new Caller), '|', (new Caller)->run(new M2), '|', (new Caller)->run(new M0), "\n";
echo $objs[0]->callHid($objs[0]), '|', $objs[0]->callHid($objs[4]), '|', $objs[1]->callHid($objs[5]), "\n";
echo t13($objs[0]), '|', t13($objs[8]), '|', t13($objs[1]), "\n";
echo implode(',', $log), "\n";
