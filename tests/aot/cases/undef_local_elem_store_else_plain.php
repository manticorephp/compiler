<?php
function names(): array { return ['en' => 'English']; }
function mk(bool $self, array $codes): array {
    if ($self) {
        foreach ($codes as $c) {
            $list[$c] = strtoupper($c);
        }
    } else {
        $list = names();
    }
    return array_flip($list);
}
echo json_encode(mk(true, ['a', 'b'])), json_encode(mk(false, [])), "\n";
