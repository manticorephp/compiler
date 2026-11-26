<?php
// the native json_decode (JsonRuntime): values, keys, escapes, UTF-8, numbers, depth, and the inputs it leaves to the parser
$docs = ['1', '-0', '-0.0', '0.1e5', '1E-2', '1e+400', '01', '1.', '9223372036854775807', '9223372036854775808', '123456789012345678', '1234567890123456789',
  'true', 'tru', '[1,]', '{"a":1,}', '{1:2}', '"é🦊"', '"\ud83e"', '"\udd8a"', '"\x"', "\"a\x01\"", "\"\xff\"", "\"\xc3\xa9\xe2\x82\xac\"", '{"a":1,"a":2,"b":[1],"b":{"c":3}}',
  '{"1":1,"01":2,"-1":3,"-0":4,"1.5":5,"9223372036854775808":6}', '{"":1}', '{"\u0000ab":1}', '[[[[[[]]]]]]', '{"a":{"b":{"c":[1,{"d":null}]}}}', " \t\n\r[ 1 , 2 ]\n",
  '[1]x', '"\/\b\f\n\r\t\"\\\\"', '[1.5e-310, 2.2250738585072014E-308, 4.9e-324, -1.25, 1e22]', '{"k":[],"o":{}}', '[true,false,null,"s",{"x":"y"}]'];
foreach ($docs as $d) {
    foreach ([[true, 512, 0], [false, 512, 0], [null, 512, JSON_OBJECT_AS_ARRAY], [true, 3, 0], [true, 512, JSON_BIGINT_AS_STRING]] as [$a, $dp, $f]) {
        echo var_export(json_decode($d, $a, $dp, $f), true), ' ', json_last_error(), "\n";
    }
    try { json_decode($d, true, 512, JSON_THROW_ON_ERROR); echo "ok\n"; } catch (JsonException $e) { echo "ex ", $e->getCode(), "\n"; }
}
$deep = str_repeat('[', 600) . str_repeat(']', 600);
var_dump(json_decode($deep), json_last_error(), count(json_decode(str_repeat('[', 500) . str_repeat(']', 500), true)));
