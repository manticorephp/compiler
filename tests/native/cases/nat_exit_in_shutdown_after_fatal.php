<?php
// An exception thrown by the exception handler is fatal; the shutdown function's exit(0) then sets the status.
register_shutdown_function(function () { echo "shutdown\n"; exit(0); });
set_exception_handler(function ($e) {
    echo "h ", $e->getMessage(), "\n";
    throw new RuntimeException('again');
});
echo "start\n";
throw new Exception('first');
