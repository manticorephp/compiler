<?php
// Native: filter_var("http://", FILTER_VALIDATE_URL) raises "Undefined array key 0" instead of answering false
// issue: #799
// @native
var_dump(filter_var("http://", FILTER_VALIDATE_URL));
