<?php
// mb_detect_encoding picks a different encoding than php for input invalid in every candidate
// issue: #1074
var_dump(mb_detect_encoding("\xef\xbb\xbf\xed\xbf\xbf", ["JIS", "UTF-8"]));
var_dump(mb_detect_encoding("\xc3\xff\xf0\x80\x80\x80\xfc", ["SJIS", "UTF-8", "EUC-JP"]));
