<?php
// One loop variable bound by a loop over cells and by loops over typed ints, strings and enum cases
enum E { case A; case B; }
function cells(): array { return json_decode('[1,"x"]'); }
foreach (cells() as $v) { var_dump($v); }
foreach ([3, 4] as $v) { var_dump($v); }
foreach (['p', 'q'] as $v) { var_dump($v); }
foreach (E::cases() as $v) { var_dump($v); }
