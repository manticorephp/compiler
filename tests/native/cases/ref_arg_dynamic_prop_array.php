<?php
function f(string $x) {
    $state = (object) ['hostVars' => [], 'vars' => [], 'n' => 0];
    $state->vars[] = $x;
    $state->vars[] = 'b';
    $state->hostVars = $state->vars;
    if ($state->hostVars) {
        array_unshift($state->hostVars, $state->hostVars[0]);
    }
    $state->n++;
    return json_encode($state);
}
echo f('a'), "\n";
