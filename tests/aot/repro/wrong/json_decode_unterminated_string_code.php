<?php
// json_decode of an unterminated string literal reports JSON_ERROR_CTRL_CHAR (3) natively where php reports JSON_ERROR_SYNTAX (4).
// issue: #829
foreach (['"abc', '["ab', '{"a":"b'] as $d) {
    var_dump(json_decode($d), json_last_error());
}
