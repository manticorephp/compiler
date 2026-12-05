<?php
// `$map[$k] ?? []` over an array whose elements are typed arrays: the probed element boxes by the buffer's hint
/** @return array<string,bool> */
function tokens(int $n): array { $t = []; for ($i = 0; $i < $n; $i++) { $t["k$i"] = true; } return $t; }
/** @return array<string, array<string,bool>> */
function build(): array {
    $map = [];
    for ($g = 0; $g < 3; $g++) {
        foreach (['a', 'b'] as $key) {
            echo $key, $g, ' ', \count($map[$key] ?? []), "\n";
            $map[$key] = tokens($g + 1);
        }
    }
    return $map;
}
var_dump(build());
