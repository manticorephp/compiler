<?php
// A nested element write through a mixed receiver takes the element type of another class's array property (compile refused; int 1 stored in a library program)
// issue: #1173
class N { public ?array $a = [3]; }
class M { public array $a = [4]; }
function nest(mixed $o): void { $o->a['x']['y'] = 'v'; }
$m = new M; $n = new N; nest($m); nest($n); echo json_encode($m->a), json_encode($n->a), "\n";
