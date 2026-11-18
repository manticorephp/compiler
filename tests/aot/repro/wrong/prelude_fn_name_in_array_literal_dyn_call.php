<?php
// A prelude function named only by a string in an array literal and called dynamically is never linked: "Call to undefined function".
// issue: #763
$names = ["array_sum", "array_product"];
foreach ($names as $n) {
    echo $n([2, 3]), "\n";
}
