<?php
function f(\stdClass $s, string $k, int $n): void {
    $s->routes[$s->mark][] = $n;
    $s->regex .= "|$k";
    $s->mark += $n;
}
$s = new \stdClass;
$s->routes = [];
$s->mark = 0;
$s->regex = '';
f($s, 'a', 1);
f($s, 'b', 2);
echo json_encode($s), "\n";
