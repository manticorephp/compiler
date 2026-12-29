<?php
// A by-reference function that returns the result of another by-value call crashes.
function lit() { return str_repeat('a', 20); }
function &f() { return lit(); }
for ($i = 0; $i < 3; $i++) echo @f(), "\n";
