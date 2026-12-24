<?php
foreach ([-1, 4294967296, PHP_INT_MIN] as $v) { try { pcntl_alarm($v); echo "no\n"; } catch (ValueError $e) { echo $e->getMessage(), "\n"; } }
var_dump(pcntl_alarm(100) >= 0, pcntl_alarm(0));
