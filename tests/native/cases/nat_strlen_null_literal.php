<?php
// (superset rule: null into a non-nullable string parameter is a TypeError; expected written by hand)
try { var_dump(strlen(null)); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { echo strtoupper(null), "|\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
echo strlen("abc"), "\n";
