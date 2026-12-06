<?php
// @nbe-openssl
$i = new SplFileInfo('/tmp/some/dir/x.txt');
$p = $i->getPathInfo();
echo get_class($p), ' ', $p->getPathname(), "\n";
echo get_class($i->getFileInfo()), ' ', $i->getFilename(), "\n";
