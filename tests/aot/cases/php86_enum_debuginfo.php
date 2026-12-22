<?php
// PHP 8.6: __debugInfo() on enums is what var_dump and print_r show
enum S: string { case H = 'h'; public function __debugInfo(): array { return ["a" => $this->value]; } }
var_dump(S::H); print_r(S::H); echo "\n"; var_export(S::H); echo "\n"; var_dump([S::H]); print_r([S::H]);
echo json_encode(S::H), "\n";
