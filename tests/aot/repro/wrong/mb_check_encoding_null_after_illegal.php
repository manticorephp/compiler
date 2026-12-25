<?php
// mb_check_encoding(null) returns true after earlier conversions saw illegal input, php returns false
// issue: #1075
mb_substitute_character("none");
var_dump(mb_convert_encoding("a\xff\xfeb", "UTF-8", "UTF-8"));
var_dump(mb_convert_encoding("\x80\x81", "UTF-16BE", "UTF-8") !== null);
var_dump(mb_check_encoding(null, "UTF-8"));
