<?php
// @nbe-openssl
// get_debug_type / gettype of a stream handle: php's resource names, open and closed.
$fh = fopen('php://memory', 'w+');
var_dump(gettype($fh), get_debug_type($fh));
fclose($fh);
var_dump(gettype($fh), get_debug_type($fh));
