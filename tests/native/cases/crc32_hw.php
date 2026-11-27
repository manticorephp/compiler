<?php
// @nbe-openssl
foreach (['', 'a', 'hello', 'The quick brown fox jumps over the lazy dog', str_repeat("\xff\x00abc", 1001), "1234567", "12345678", "123456789"] as $s) {
    echo crc32($s), ' ', hash('crc32b', $s), ' ', hash('crc32', $s), ' ', bin2hex(hash('crc32b', $s, true)), "\n";
}
