<?php
// An uncaught exception: php's fatal line, then the shutdown functions, then the destructors; status 255.
class D
{
    public function __destruct() { echo "dtor\n"; }
}
$d = new D();
register_shutdown_function(function () { echo "shutdown\n"; });
echo "main\n";
throw new RuntimeException("boom");
