<?php
// the realpath cache is bounded: many distinct paths do not grow the process without limit
$d = sys_get_temp_dir() . '/nbe_rpb_' . getmypid();
mkdir($d);
touch("$d/f");
$d = realpath($d);
$before = memory_get_peak_usage();
for ($i = 0; $i < 50000; $i++) {
    realpath($d . str_repeat("/", $i % 9000 + 1) . "f");
    realpath("$d/" . ($i % 7) . '/../f');
}
echo realpath("$d/f") === "$d/f" ? "ok\n" : "bad\n";
$after = memory_get_peak_usage();
echo ($after - $before) < 64 * 1024 * 1024 ? "flat\n" : "grew\n";
unlink("$d/f"); rmdir($d);
