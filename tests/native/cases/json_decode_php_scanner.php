<?php
// json_decode over malformed / unicode / number-edge documents: php's scanner exactly (error codes, flags, depth)
$docs = ["[1]","[[1]]","\"abc","TRUE","tru","1\0","-0","-0.0","01","1.","1e","[1,]","{\"a\":1,}","\"\\x\"","\"\\u12\"","\"\\ud800\"","\"\\udc00\"","\"\\ud800\\u0041\"","\"a\xe2\x82\"","{\"\\u0000a\":1}","[1 2]","\"\x01\"","  ","","9223372036854775808","-9223372036854775808","1E400","[\"\xff\"", "[\"a\" \"\x01\"]","[\"\xff\",\x01]","\"\\ud83d\\ude00\"","\"\xf0\x9f\x98\x80\"","\"\xed\xa0\x80\"","\"\xc0\xaf\"","{\"\":1}","{\"a\":{\"b\":[1,{\"c\":null}]}}","[\"\x01\"","[1","{","{\"a\"","{\"a\":","{1:2}","nul","truex","[true,false,null]","\"\\/\\b\\f\\n\\r\\t\\\"\\\\\"","-","-a","1.5e+3","1.5E-3","2e5","\"\\u00e9\\u20ac\"","\"\\uD834\\uDD1E\"","\"\\uDBFF\"x","[\"a\xe2\x82\",\"\x01\"]","12345678901234567890","-12345678901234567890","0.1","[]","{}","[[]]","{\"a\":[]}","\t[\n1\r]\n"," 1 ","\"\x7f\"","\"\x1f\"","[\"\\ud800\xff\"]","{\"a\":1,\"a\":2}","\"\\u0000\"","{\"\\u0000\":1}","1 2","[1]x","\xef\xbb\xbf[1]","+1",".5","0x10","Infinity","NaN","[-]","\"\\uZZZZ\"","\"\\u00G0\""];
$modes = [[1, true, 0], [2, true, 0], [512, false, 0], [512, true, 2], [512, true, 1048576], [512, false, 2097152], [512, null, 1]];
foreach ($docs as $i => $s) {
    foreach ($modes as [$d, $a, $f]) {
        $r = json_decode($s, $a, $d, $f);
        $e = json_last_error();
        echo $i, ' d=', $d, ' f=', $f, ': ', str_replace("\n", ' ', var_export($r, true)), ' e=', $e, ' ', json_last_error_msg(), "\n";
    }
}
var_dump(json_validate('{"a":[1,2]}'), json_validate('{"a":[1,2]'), json_last_error(), json_validate("[\"\xff\"]", 512, JSON_INVALID_UTF8_IGNORE));
