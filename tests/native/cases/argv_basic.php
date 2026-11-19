<?php
// $argc / $argv from main's arguments (StdRuntime::START saves them; __mir_argc / __mir_argv_at read them).
echo $argc, "\n";
var_dump(count($argv) === $argc, basename($argv[0]) !== "", $argv[1] ?? "none");
