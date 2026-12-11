<?php
function u(string $json) {
    $rows = json_decode($json, true);
    foreach ($rows as $row) {
        $row['c'][] = 'extra';
        $x = end($row['c']);
        echo $x, ' ', key($row['c']), ' ', current($row['c']), "\n";
        echo reset($row['c']), ' ', next($row['c']), "\n";
    }
    try { end($rows[0]['n']); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    echo json_encode($rows), "\n";
}
u('[{"c":["a","b"],"n":1},{"c":["z"],"n":2}]');
