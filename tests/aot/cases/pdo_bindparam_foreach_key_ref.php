<?php
// PDOStatement::bindParam keeps $id / $data by reference; a foreach over an erased array binds its keys and values into them
function save(array $values, string $driver): array {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE t (id TEXT, data BLOB)');
    $stmt = $pdo->prepare('INSERT INTO t VALUES (?, ?)');
    if ('sqlsrv' === $driver) {
        $stmt->bindParam(1, $id);
        $stmt->bindParam(2, $data, \PDO::PARAM_LOB);
    } else {
        $stmt->bindParam(1, $id);
        $stmt->bindParam(2, $data, \PDO::PARAM_LOB);
    }
    $failed = [];
    foreach ($values as $id => $data) {
        if (!$stmt->execute()) { $failed[] = $id; }
    }
    return $pdo->query('SELECT id, data FROM t')->fetchAll(PDO::FETCH_NUM);
}
foreach (save(['a' => 'x', 'b' => 'y'], 'sqlite') as $r) { echo implode('=', $r), "\n"; }
