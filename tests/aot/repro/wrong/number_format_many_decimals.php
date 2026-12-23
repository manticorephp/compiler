<?php
// number_format() with more than 18 decimals throws ArithmeticError
// issue: #992
echo number_format(1.5, 30), "\n";
