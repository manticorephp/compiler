<?php
// Rewriting and appending to a nested element of an array parameter inside a foreach over it segfaults the native backend.
// issue: #900
class Sep {}
function norm(array $options): array {
    foreach ($options as $group => $opts) {
        foreach ($opts as $class => $opt) {
            $options[$group] = [];
            $options[$group][] = 'x';
            $options[$group][] = new Sep();
        }
    }
    return $options;
}
echo json_encode(norm(['a' => ['x' => [3, 1, 2]], 'b' => ['q' => 5, 'z' => 9]])), "\n";
