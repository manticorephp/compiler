<?php
echo PHP_VERSION, " ", PHP_VERSION_ID, "\n";
echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION, ".", PHP_RELEASE_VERSION, "\n";
echo zend_version(), " ", phpversion(), "\n";
var_dump(PHP_VERSION_ID >= 80600, version_compare(PHP_VERSION, "8.6.0", ">="));
