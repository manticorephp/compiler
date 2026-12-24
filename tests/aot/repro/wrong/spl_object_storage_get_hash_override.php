<?php
// SplObjectStorage ignores a subclass's getHash() override: objects that hash alike stay separate entries.
// issue: #1098
class S extends SplObjectStorage { public function getHash(object $o): string { return get_class($o); } }
$s = new S;
$s[new stdClass] = 1;
$s[new stdClass] = 2;
echo count($s), "\n";
