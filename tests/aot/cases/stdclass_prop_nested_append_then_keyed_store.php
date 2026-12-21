<?php
// a nested append on a stdClass property, then a keyed store of another shape into the same property
function walk(\stdClass $state): void {
    foreach ([1, 2, 3, 4] as $i) {
        if ($i === 2) {
            $state->routes[$state->mark][] = [$i];
            continue;
        }
        $state->mark += 3;
        $state->routes[$state->mark] = [[$i]];
    }
    $state->extra[7][] = 'x';
    $state->extra[9] = ['y'];
}
$state = (object) ['routes' => [], 'mark' => 0, 'extra' => []];
walk($state);
echo json_encode($state->routes), json_encode($state->extra), "\n";
