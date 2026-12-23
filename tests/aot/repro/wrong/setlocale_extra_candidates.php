<?php
// setlocale() accepts no extra locale candidates after the first
// issue: #991
var_dump(setlocale(LC_ALL, 'xx', 'C'));
