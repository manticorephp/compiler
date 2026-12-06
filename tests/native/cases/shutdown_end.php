<?php
// The shutdown functions run when the script ends, before the globals' destructors; die("...") prints and exits 0
// from inside one of them, the rest of the queue skipped.
class D
{
    public function __destruct() { echo "dtor\n"; }
}
$d = new D();
$m = [1, 2];
register_shutdown_function(function () use ($m) { echo "shutdown ", count($m), "\n"; });
register_shutdown_function('stop');
register_shutdown_function(function () { echo "skipped\n"; });
function stop(): void
{
    die("bye\n");
}
echo "main\n";
