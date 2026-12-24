<?php
// mb_substr_count() with an empty needle and an unknown encoding reports the encoding, php reports the empty needle
// issue: #1095
$h = "abc";
try { mb_substr_count($h, "", "bogus"); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
