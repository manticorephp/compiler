<?php
class Real {}
function probe(string $n): void { var_dump(class_exists($n), class_exists($n)); }
probe('Later');
probe('later');
probe('Real');
class_alias('Real', 'Later');
probe('Later');
probe('later');
probe('\\Later');
probe('Never');
var_dump(method_exists('Never', 'x'), is_subclass_of('Never', 'Real'));
probe('\\Real');
class_alias('\\Real', '\\Other');
probe('Other');
probe('\\other');
