<?php
final class Ty { public function __construct(public ?string $class = null) {} }
final class Ob { public function __construct(public Ty $type) {} }
final class Pa { public function __construct(public Ob $object) {} }
function clsOf(Pa $b): string { $cls = $b->object->type->class ?? null; return $cls === null ? '(none)' : $cls; }
echo clsOf(new Pa(new Ob(new Ty('A')))), ' ', clsOf(new Pa(new Ob(new Ty()))), "\n";
