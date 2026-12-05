<?php
// string concat: 50 × 200k temporaries and `.=` appends.
$t = 0;
for ($r = 0; $r < 50; $r++) { $s = ""; for ($i = 0; $i < 200000; $i++) { $p = "x" . $i . "y"; $s .= $p . ","; $t += strlen($p); } $t += strlen($s); }
echo $t, "\n";
