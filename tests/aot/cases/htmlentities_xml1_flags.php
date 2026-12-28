<?php
// ENT_XML1 escapes only the five characters XML names, and writes ' as &apos;.
$s = "é © € '\"<>& \u{1F600}";
foreach (['compat' => ENT_COMPAT, 'quotes' => ENT_QUOTES, 'noquotes' => ENT_NOQUOTES] as $name => $quotes) {
    echo $name, ": ", htmlentities($s, $quotes | ENT_XML1), "\n";
    echo $name, ", html 4.01: ", htmlentities($s, $quotes | ENT_HTML401), "\n";
    echo $name, ", xhtml: ", htmlentities($s, $quotes | ENT_XHTML), "\n";
}
echo htmlentities("&eacute; &apos; &amp; &#39;", ENT_QUOTES | ENT_XML1, 'UTF-8', false), "\n";
foreach ([ENT_XML1, ENT_XHTML, ENT_HTML401] as $doc) {
    echo htmlspecialchars("&eacute; &apos; &amp; &lt; &gt; &quot; &#39; &foo;", ENT_QUOTES | $doc, 'UTF-8', false), "\n";
}
var_dump(htmlentities("\xff<", ENT_XML1));
var_dump(htmlentities("\xff<", ENT_XML1 | ENT_SUBSTITUTE));
var_dump(htmlentities("\xff<", ENT_XML1 | ENT_IGNORE));
var_dump(htmlentities("plain", ENT_XML1), htmlentities("é", ENT_XML1));
