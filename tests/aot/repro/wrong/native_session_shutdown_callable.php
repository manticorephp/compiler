<?php
// Native: session_start() raises "function session_write_close not found" registering its shutdown callable
// issue: #798
// @native
session_start();
$_SESSION["a"] = 1;
echo session_status(), "\n";
