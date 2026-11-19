<?php
// getenv() with no argument: the whole environ (libc environ: __mir_env_count / __mir_env_at, Darwin _NSGetEnviron).
$e = getenv();
var_dump(is_array($e), count($e) > 0, isset($e["PATH"]) && $e["PATH"] === getenv("PATH"));
