<?php
// substr of a float / int / bool subject: its string form (DateCaster: substr($interval->f, 2))
function fmt(float $f, int $n, bool $b): string { return substr($f, 2) . '|' . substr($n, 1, 2) . '|' . substr($b, 0); }
echo fmt(0.123456, 98765, true), "\n";
$i = new DateInterval('PT1S');
echo var_export(substr((string)$i->f, 0), true), "\n";
