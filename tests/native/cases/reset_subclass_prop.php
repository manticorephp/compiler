<?php
abstract class Assoc { public string $name = 'a'; }
final class Owning extends Assoc { public array $cols = ['x' => 'c1', 'y' => 'c2']; }
final class Inverse extends Assoc { public array $cols = ['z' => 'c9']; }
function first(Assoc $a): string { return (string)reset($a->cols); }
function last(Assoc $a): string { return (string)end($a->cols); }
echo first(new Owning()), first(new Inverse()), last(new Owning()), "\n";
