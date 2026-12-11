<?php
class H { public array $a { get => [1, 2]; } public int $n { get => 5; } public ?object $o { get => null; } }
$h = new H;
echo isset($h->a) ? 'Y' : 'N', isset($h->n) ? 'Y' : 'N', isset($h->o) ? 'Y' : 'N', ($h->a[1] ?? 'd'), "\n";
for ($i = 0; $i < 3; $i++) { echo isset($h->a) ? 'Y' : 'N'; }
echo "\n";
