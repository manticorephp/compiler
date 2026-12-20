<?php
function ask(mixed $value): array { return $value; }
foreach ([['ok'], 'x', 42, null, new stdClass] as $input) {
    try {
        echo json_encode(ask($input)), "\n";
    } catch (TypeError $e) {
        echo "TE\n";
    }
}

function probe_value(mixed $value): mixed {
    echo "called\n";
    return $value;
}
function checked(mixed $value): array {
    return probe_value($value);
}
function nullable(mixed $value): ?array {
    return $value;
}
function union_nullable(mixed $value): array|null {
    return $value;
}
foreach ([[1, 2], 'x'] as $value) {
    try {
        echo json_encode(checked($value)), "\n";
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
}
foreach ([null, ['a' => 1], 10] as $value) {
    try {
        echo json_encode(nullable($value)), "\n";
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        echo json_encode(union_nullable($value)), "\n";
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
}

function tick(): int {
    echo "called\n";
    return 1;
}
function bad(): array {
    return tick();
}
try {
    bad();
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}

$closure = static function (mixed $value): array { return $value; };
$arrow = static fn(mixed $value): ?array => $value;
function specialized(array $values, mixed $value): ?array {
    if (count($values) > 0) {
        return $value;
    }
    return [];
}
try {
    $closure('x');
} catch (TypeError $e) {
    echo "closure rejected string\n";
}
var_dump($arrow(null));
try {
    $arrow('x');
} catch (TypeError $e) {
    echo "arrow rejected string\n";
}
var_dump(specialized([1, 2], null));
try {
    specialized(['s'], 'x');
} catch (TypeError $e) {
    echo "specialized rejected string\n";
}
