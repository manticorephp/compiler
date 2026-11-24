<?php
$w = [" 1", "1e3", ".5", "-.5", "abc", "", "0x1A", " ", "1 ", "1", "1000", "0.5", "+.5", "-", ".", "e5", "1e", " \t\n1", "inf", "nan", "0", "00", "-0", "0.0", "1e1000", "9223372036854775808", "abc "];
foreach ($w as $a) {
    $o = "";
    foreach ($w as $b) { $o .= ($a == $b ? "1" : "0"); }
    echo json_encode($a), " ", $o, "\n";
}
foreach (["abc", "1", " 1", "1 ", "x", "", ".5", "1e3"] as $a) {
    echo json_encode($a), " ", var_export(is_numeric($a), true), " ", $a <=> "1", " ", (int)$a, " ", (float)$a, "\n";
}
