<?php
function f(array $links){ $r=$links; $e=[]; $j=[]; if(count($links)>9){ mysqli_poll($r,$e,$j,0);} echo count($r); } f([]);
