<?php
// A string callable handed through a method callable param into a variadic arrives as a Closure object, not the string.
// issue: #848
interface Bus { public function send(string $m, mixed ...$ctx): string; }
final class B implements Bus { public function send(string $m, mixed ...$ctx): string { return $m . count($ctx) . gettype($ctx[0]) . gettype($ctx[1]) . gettype($ctx[2]); } }
final class W { public function __construct(private Bus $bus) {} public function go(callable $cb, bool &$save, ?float $beta): string { return $this->bus->send('m', $cb, $save, $beta); } }
$s = true;
echo (new W(new B()))->go('strlen', $s, null), "\n";
