<?php
final class Ctx {
    /** @param array<string, mixed> $aliases */
    public function __construct(public array $templates = [], public mixed $aliases = []) {}
}
function look(?Ctx $c, string $id): string {
    if (isset($c?->aliases[$id])) { return 'alias:' . json_encode($c->aliases[$id]); }
    if (isset($c?->templates[$id])) { return 'tpl'; }
    return 'none';
}
$c = new Ctx(['t' => 1], ['a' => [1, 2]]);
echo look($c, 'a'), look($c, 't'), look($c, 'z'), look(null, 'a'), "\n";
