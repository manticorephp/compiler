<?php
// native: a Closure[] copied to a second local whose source is then unset frees closures the copy still holds (SIGSEGV in obj_release).
// issue: #835
// @native
final class Pad { public string $s; public function __construct(int $i) { $this->s = str_repeat('p', 10 + $i); }
  public function hook(): \Closure { return function (): int { return strlen($this->s); }; } }
function mkc(int $v): \Closure { return (new Pad($v))->hook(); }
/** @return array<int, \Closure> */
function srcc(int $i): array { /** @var array<int, \Closure> $a */ $a = []; $a[] = mkc($i); $a[] = mkc($i + 1); return $a; }
function b_copy(int $i): int { $a = srcc($i); $z = $a; unset($a); $n = 0; foreach ($z as $f) { $n += $f(); } return $n; }
$s = 0; for ($i = 0; $i < 3; $i++) { $s += b_copy($i); } echo $s, "\n";
