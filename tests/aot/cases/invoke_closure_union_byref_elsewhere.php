<?php
// a dynamic call over a closure match where some other closure of the program takes the argument by reference
class Route { public function __construct(public string $path) {} public function getPath(): string { return $this->path; } }
function bump(string $n, Route &$r): string { $r = new Route($r->path . '!'); return $n; }
function sortVals(array $routes, string $sort): array {
    $get = match ($sort) {
        'name' => static fn (string $name, Route $route) => strtolower($name),
        'path' => static fn (string $name, Route $route) => strtolower($route->getPath()),
        default => throw new InvalidArgumentException('no'),
    };
    $vals = [];
    foreach ($routes as $name => $route) { $vals[$name] = $get($name, $route); }
    asort($vals);
    return $vals;
}
$rs = ['B' => new Route('/Z'), 'a' => new Route('/y')];
var_dump(sortVals($rs, 'name'), sortVals($rs, 'path'));
$f = 'bump'; $r = new Route('/q'); echo $f('k', $r), ' ', $r->path, "\n";
$g = function (string $n, Route &$r): string { $r = new Route($r->path . '?'); return $n; };
$r2 = new Route('/w'); echo $g('m', $r2), ' ', $r2->path, "\n";
