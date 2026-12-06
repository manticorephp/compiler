<?php
function parse(string $query): array
{
    $q = ['a=1', 'b[]=2', 'b[]=3'];
    @parse_str(implode('&', $q), $q);
    return $q;
}
var_dump(parse(''));
