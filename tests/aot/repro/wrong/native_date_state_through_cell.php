<?php
// Native backend: (array) of a DateTime held in a mixed value lists its slots, and serialize state does not round-trip.
// issue: #785
// @native
function arr(mixed $o): array { return (array)$o; }
$d = new DateTimeImmutable("2024-03-04 05:06:07.25", new DateTimeZone("UTC"));
print_r(arr($d));
$s = serialize($d);
echo unserialize($s)->format('Y-m-d H:i:s.u e'), "\n";
