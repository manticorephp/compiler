<?php
// `$GLOBALS['r'] = &$z` inside a function rebinds the global to the local's reference.
// issue: #1186
function bind(): void
{
    $z = "local";
    $GLOBALS['r'] = &$z;
    $z = "changed";
}

$r = "global";
bind();
var_dump($r);
