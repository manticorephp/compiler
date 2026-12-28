<?php
// htmlentities() with ENT_XML1 emits HTML named entities and &#039; where php escapes only the XML five
// issue: #1065
echo htmlentities("é © '<'", ENT_QUOTES | ENT_XML1), "\n";
