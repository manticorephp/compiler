<?php
function pick(array $a, int|string $k, mixed $v): array { return [...$a, $k => $v, 'z' => 1]; }
print_r(pick(['a', 'b'], 7, 'x'));
print_r(pick(['q' => 1], 'k', 'y'));
print_r(pick([], 0, 'first'));
