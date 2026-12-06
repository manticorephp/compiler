<?php
parse_str('a=1&b[]=2&b[]=3&c[x][y]=4&c[x][z]=5&d[0][1]=6&a=7&e%5B0%5D=8&c[w]=9', $r);
echo json_encode($r), "\n";
