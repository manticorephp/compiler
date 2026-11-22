<?php
enum Suit { case H; }
class A { public static function tag() { return 'A'; } public function who() { return static::tag(); } private function hid() {} }
class B extends A { public static function tag() { return 'B'; } }
class C { public static array $stack = []; public static function push($x) { static::$stack[] = $x; return count(static::$stack); } }
function bits(mixed $a, mixed $b) { return $a ^ $b; }
function inv(mixed $a) { return ~$a; }
function fl(mixed $x) { try { return floor($x); } catch (TypeError $e) { return $e->getMessage(); } }
$xs = [2, 'z'];
echo sprintf('%d-%s-%s', 1, ...$xs), "\n";
echo max(1, ...[7, 2]), ' ', min(5, ...[3, 9]), "\n";
$a = [9];
echo array_unshift($a, 1, ...[2, 3]), ' ', implode(',', $a), "\n";
$m = 'who';
var_dump(method_exists(new B(), $m), method_exists('A', 'HID'), method_exists('B', 'nope'), method_exists(Suit::H, 'cases'));
$cn = 'B';
var_dump(method_exists($cn, 'tag'));
echo (new B())->who(), (new A())->who(), "\n";
echo C::push(1), C::push(2), "\n";
$k = 0;
for ($i = 0; $i < 3; $i++) { foreach ([1, 2, 3] as $v) { $k += $v; if ($v === 2) { break 2; } } }
echo $k, "\n";
try { echo (string)Suit::H; } catch (Error $e) { echo $e->getMessage(), "\n"; }
var_dump(bits("ab", "\x01\x01"), bits(12, 10), bits("6", 3), inv(5), inv("\x0f"));
try { bits([], 1); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { inv(null); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
var_dump(fl(2.5), fl("3.5"), fl("x"));
$t = fn($x) => $x > 0 ? $x : throw new RuntimeException('neg');
try { if ($t(1) && $t(-1)) { echo "no\n"; } } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
$h = static fn() => throw new LogicException('arrow');
try { $h(); } catch (LogicException $e) { echo $e->getMessage(), "\n"; }
echo !"0" ? "f" : "t", !"a" ? "f" : "t", "\n";
