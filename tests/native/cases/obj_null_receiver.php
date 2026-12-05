<?php
// A member access on null: php's Error for a call / assignment; a read warns in php and throws here (superset rule).
final class M
{
    public string $data = 'd';
    public function get(): string { return $this->data; }
}

function maybe(int $n): ?M
{
    return $n > 100 ? new M() : null;
}

foreach (['read', 'write', 'call'] as $what) {
    try {
        $m = maybe(1);
        if ($what === 'read') {
            echo $m->data, "\n";
        } elseif ($what === 'write') {
            $m->data = 'x';
        } else {
            echo $m->get(), "\n";
        }
        echo "no throw\n";
    } catch (\Error $e) {
        echo get_class($e), ": ", $e->getMessage(), "\n";
    }
}
echo maybe(500)->get(), "\n";
