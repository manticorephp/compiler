<?php
// php's realpath cache: a hit is served for 120 s (stale after an external change), failures are not cached,
// clearstatcache(true) / unlink / rename / rmdir drop it
$d = sys_get_temp_dir() . '/nbe_rp_' . getmypid();
@mkdir($d);
$d = realpath($d);
mkdir("$d/t1"); mkdir("$d/t2");
$show = fn($v) => $v === false ? 'false' : str_replace($d, 'D', $v);
echo $show(realpath("$d/nope")), "\n";
touch("$d/nope");                       // a failure was not cached
echo $show(realpath("$d/nope")), "\n";
symlink("$d/t1", "$d/ln");
echo $show(realpath("$d/ln")), "\n";
shell_exec('ln -sfn ' . escapeshellarg("$d/t2") . ' ' . escapeshellarg("$d/ln"));
echo $show(realpath("$d/ln")), " stale\n";   // cached: still t1
clearstatcache(true);
echo $show(realpath("$d/ln")), " cleared\n";
unlink("$d/ln");
symlink("$d/t1", "$d/ln");
echo $show(realpath("$d/ln")), "\n";
shell_exec('ln -sfn ' . escapeshellarg("$d/t2") . ' ' . escapeshellarg("$d/ln"));
unlink("$d/nope");                      // drops the cache
echo $show(realpath("$d/ln")), " after unlink\n";
shell_exec('ln -sfn ' . escapeshellarg("$d/t1") . ' ' . escapeshellarg("$d/ln"));
rename("$d/t2", "$d/t3");               // drops the cache
echo $show(realpath("$d/ln")), " after rename\n";
echo $show(realpath("$d/t3/..")), "\n";
chdir($d);
echo $show(realpath('t1')), ' ', $show(realpath('.')), "\n";
unlink("$d/ln"); rmdir("$d/t1"); rmdir("$d/t3"); rmdir($d);
echo $show(realpath($d)), "\n";
