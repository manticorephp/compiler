<?php
// A compound assignment to an element of a dynamic property's array throws "array offset on value of type null"
// issue: #1188
$p = new stdClass;
$p->xs = [1];
$p->xs[0] += 5;
echo json_encode($p), "\n";
