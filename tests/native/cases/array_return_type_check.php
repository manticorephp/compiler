<?php
function ask_native(mixed $value): array {
    return $value;
}
echo count(ask_native([1, 2])), "\n";
try {
    ask_native('x');
    echo "missed TypeError\n";
} catch (TypeError $e) {
    echo "TE\n";
}
