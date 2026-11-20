<?php
// @nbe-openssl
// json_encode validates UTF-8 like php_next_utf8_char: fail, ignore or substitute a malformed sequence
$bad = ["\xff", "a\xc3", "\xc0\xaf", "\xe0\x80\xaf", "\xed\xa0\x80", "\xf4\x90\x80\x80", "\xe2\x82", "\xe2\x28\xa1", "\xf0\x9f\x98", "ok\xc3\xa9", "\u{1F600}", "\u{2028}"];
foreach ([0, JSON_INVALID_UTF8_IGNORE, JSON_INVALID_UTF8_SUBSTITUTE, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE, JSON_PARTIAL_OUTPUT_ON_ERROR, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS] as $f) {
    foreach ($bad as $s) {
        echo bin2hex((string)json_encode($s, $f)), ' ', json_last_error(), "\n";
    }
}
var_dump(json_encode(["k\xff" => 1], JSON_PARTIAL_OUTPUT_ON_ERROR), json_last_error());
var_dump(json_encode(["1e999", "12", " 7 "], JSON_NUMERIC_CHECK));
var_dump(json_encode([1, fopen('php://memory', 'r')]), json_last_error(), json_encode([fopen('php://memory', 'r')], JSON_PARTIAL_OUTPUT_ON_ERROR));
try { json_encode("\xff", JSON_THROW_ON_ERROR); } catch (JsonException $e) { echo $e->getCode(), ' ', $e->getMessage(), "\n"; }
