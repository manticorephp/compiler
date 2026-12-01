<?php
// A method call on a receiver of a class the program never declares is dead code (allowUndefined packages: symfony-console Process).
// @allow-undefined-traps
function tail(string $log): string
{
    $p = new \Vendor\Missing\Process(['tail', $log]);
    $p->run();
    return $p->getOutput();
}
if (getenv('NEVER_SET_X') === 'yes') { echo tail('x'); }
echo "ok\n";
