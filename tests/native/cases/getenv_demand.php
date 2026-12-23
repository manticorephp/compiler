<?php
// One-round stdlib demand: `getenv($name)` / `putenv($a)` reach the argument checks the front end adds.
var_dump(putenv('NBE_DEMAND=1'), getenv('NBE_DEMAND'));
