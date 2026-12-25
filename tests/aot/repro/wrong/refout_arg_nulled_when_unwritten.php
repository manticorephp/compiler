<?php
// A by-reference out argument is nulled when the builtin fails, where php leaves the old value.
// issue: #1107
$key = openssl_pkey_new(['private_key_bits' => 2048]);
$out = 'untouched';
var_dump(openssl_private_encrypt(str_repeat('a', 4000), $out, $key));
var_dump($out);
