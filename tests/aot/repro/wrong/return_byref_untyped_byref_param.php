<?php
// A by-reference function that returns its untyped by-reference parameter (`function &id(&$p) { return $p; }`) hands back garbage instead of a reference to the caller's variable.
// issue: #757
function &id(&$p)
{
    return $p;
}
$q = 1;
$z = &id($q);
$z = 7;
echo $q, "\n";
