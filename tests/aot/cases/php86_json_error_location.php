<?php
// json_last_error_msg() and JsonException name the failing token's line:column (code points)
function show(string $s, int $depth = 512, bool $assoc = false): void {
    json_decode($s, $assoc, $depth);
    echo json_last_error(), ' ', json_last_error_msg(), "\n";
    try { json_decode($s, $assoc, $depth, JSON_THROW_ON_ERROR); } catch (JsonException $e) { echo '  ', $e->getCode(), ' ', $e->getMessage(), "\n"; }
}
$docs = ['', '  ', "\n", '{"a":1,}', '[1,2', "[\n  1,\n  x]", "[\r\n1,\r\n}", "[\r1,}", '1 2', '{"é":"ü",}', ' tru', 'truex', '-', '01',
    '1.', '[1.5e, 2]', '1e+', '{1:2}', '{"a" 1}', '[1] ]', '[1}', '{"a":1]', '[}', "\"ab\x01\"", "[\t\"ééé\x01\"]", '"\ud800"', '{"a":1,"b":"\ud800x"}',
    '[1,"abc', '"a\qb"', "\"\xff\"", "[\"a\",\n \"\xff\"]", '["€😀", x]', '["\u00e9\ud83d\ude00", x]', "[1,\x00]", '[1,2]'];
foreach ($docs as $s) { echo addcslashes($s, "\0..\37\177..\377"), "\n"; show($s); }
foreach (['[[[1]]]', '[1,[2]]', "{\"a\":\n{\"b\":{}}}", '{"a":[1,2,[3]] }', '[ [ [ ] ] , 1]'] as $s) {
    foreach ([1, 2, 3] as $d) { echo $d, ' '; show($s, $d); }
}
show('{"a":1,"\u0000b":2,"c":3}');
show('[{"\u0000b":[1,2]}, 5]');
show('{"\u0000b":2}', 512, true);
var_dump(json_validate('[1,]'));
echo json_last_error_msg(), "\n";
json_encode("\xff");
echo json_last_error_msg(), "\n";
