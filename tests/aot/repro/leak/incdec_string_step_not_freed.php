<?php
// ++ on a string held in a mixed local allocates a new string each step that is never freed (the stepped local is excluded from ownership).
// issue: #747
function run(int $n): void {
    for ($i = 0; $i < $n; $i++) { $s = "k" . ($i % 7); $s++; $t = "z" . str_repeat("y", 40); $t++; }
}
run(1000);
$m0 = memory_get_peak_usage();
run(200000);
echo (memory_get_peak_usage() - $m0) < 1000000 ? "flat\n" : "grows\n";
