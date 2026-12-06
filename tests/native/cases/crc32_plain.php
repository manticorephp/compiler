<?php
foreach (['', 'a', 'hello', 'The quick brown fox jumps over the lazy dog', str_repeat("\xff\x00abc", 1001), "1234567", "12345678", "123456789"] as $s) {
    echo crc32($s), "\n";
}
