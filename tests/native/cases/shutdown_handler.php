<?php
// A shutdown function that throws goes to the exception handler and the queue carries on.
set_exception_handler(function ($e) { echo "handler: ", $e->getMessage(), "\n"; });
register_shutdown_function(function () { echo "s1\n"; throw new RuntimeException('from s1'); });
register_shutdown_function(function () { echo "s2\n"; });
echo "main\n";
