<?php
// htmlentities() with ENT_HTML5 uses the HTML 4.01 entity table and &#039; instead of the HTML5 names and &apos;
// issue: #1064
echo htmlentities("a+b='c'\n[x]", ENT_QUOTES | ENT_HTML5), "\n";
