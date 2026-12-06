<?php

// Zend-hosted tools (tools/native_*_test.php): the compiler's libc-FFI helpers they reach, over php's own functions.

namespace Manticore;

if (!\function_exists('Manticore\write_file')) {
    function write_file(string $path, string $bytes): bool
    {
        return \file_put_contents($path, $bytes) === \strlen($bytes);
    }
}

if (!\function_exists('Manticore\append_file_bytes')) {
    function append_file_bytes(string $path, string $bytes): bool
    {
        return \file_put_contents($path, $bytes, \FILE_APPEND) === \strlen($bytes);
    }
}
