<?php
interface I0 {} class P0 implements I0 {} class A0 extends P0 {} class B0 {}
class CL { private static array $h = [];
  public function __construct(private readonly array $m) {}
  public function names(object $a, string $e): array {
    if (!$l = $this->m[$e] ?? []) { return []; }
    $names = []; $class = $a::class;
    $hier = self::$h[$class] ??= [$class => $class] + class_parents($class) + class_implements($class);
    foreach ($hier as $class) { if (isset($l[$class])) { $names[] = $e . '.' . $class; } }
    return $names; } }
$c = new CL(['e' => ['P0' => true, 'I0' => true, 'B0' => true]]);
for ($i = 0; $i < 4; $i++) { echo json_encode([$c->names(new A0, 'e'), $c->names(new B0, 'e'), $c->names(new A0, 'x')]), "\n"; }
for ($i = 0; $i < 5000; $i++) { $c->names($i % 2 ? new A0 : new B0, 'e'); } echo "ok\n";
