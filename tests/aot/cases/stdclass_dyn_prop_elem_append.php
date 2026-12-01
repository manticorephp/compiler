<?php
// an element append to a dynamic property of a `(object) [...]` stdClass, from a closure capturing the object
function dump(array $names): array {
    $state = (object) ['mark' => 0, 'vars' => []];
    $state->getVars = static function ($m) use ($state) {
        if ('_route' === $m[1]) { return '?:'; }
        $state->vars[] = $m[1];
        return '';
    };
    $out = [];
    foreach ($names as $n) { $out[] = ($state->getVars)([0, $n]); }
    $state->mark++;
    return [$out, $state->vars, $state->mark];
}
var_dump(dump(['_route', 'id', 'slug']));
