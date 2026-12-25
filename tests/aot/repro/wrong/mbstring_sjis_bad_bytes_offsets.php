<?php
// mb_strpos(), mb_stripos(), mb_substr_count() and mb_str_pad() in SJIS differ from php on ill-formed input bytes
// issue: #1094
foreach ([["\x81", "\x81\x7f"], ["\xff", "\x81\xb1"], ["a\xe0\xff", "\x82"], ["ba\x82\x80\x40", "\x40"], ["b\x81\xff", "b"]] as [$h, $n]) {
    echo var_export(mb_strpos($h, $n, 0, 'SJIS'), true), ' ', var_export(mb_stripos($h, $n, 0, 'SJIS'), true), ' ',
        mb_substr_count($h, $n, 'SJIS'), ' ', bin2hex(mb_str_pad($h, 8, '-', STR_PAD_RIGHT, 'SJIS')), "\n";
}
