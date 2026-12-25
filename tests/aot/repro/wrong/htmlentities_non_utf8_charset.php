<?php
// htmlentities() ignores a non-UTF-8 $encoding: ISO-8859-1 bytes are not turned into named entities
// issue: #1066
echo bin2hex(htmlentities("\xe9<\xa9", ENT_QUOTES, 'ISO-8859-1')), "\n";
echo bin2hex(htmlentities("\xc3\xa9", ENT_QUOTES, 'ISO-8859-1')), "\n";
echo htmlentities("<", ENT_QUOTES, null), "\n";
