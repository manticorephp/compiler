<?php
// PdoAdapter::doSave shape: bindParam keeps $id / $data, a foreach over a marshalled (erased) array binds them
interface M { public function marshall(array $values, ?array &$failed): array; }
final class DM implements M {
    public function marshall(array $values, ?array &$failed): array {
        $failed = [];
        $out = [];
        foreach ($values as $k => $v) { $out[$k] = serialize($v); }
        return $out;
    }
}
final class Ad {
    private ?\PDO $conn = null;
    public function __construct(private M $marshaller) {}
    private function getConnection(): \PDO {
        if (!isset($this->conn)) { $this->conn = new \PDO('sqlite::memory:'); $this->conn->exec('CREATE TABLE t (id TEXT, data BLOB)'); }
        return $this->conn;
    }
    public function doSave(array $values, int $lifetime): array|bool {
        if (!$values = $this->marshaller->marshall($values, $failed)) { return $failed; }
        $conn = $this->getConnection();
        $driver = $conn->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $sql = 'INSERT INTO t VALUES (:id, :data)';
        try {
            $stmt = $conn->prepare($sql);
        } catch (\PDOException $e) {
            $stmt = $conn->prepare($sql);
        }
        if ('sqlsrv' === $driver || 'oci' === $driver) {
            $stmt->bindParam(1, $id);
            $stmt->bindParam(2, $id);
            $stmt->bindParam(3, $data, \PDO::PARAM_LOB);
        } else {
            $stmt->bindParam(':id', $id);
            $stmt->bindParam(':data', $data, \PDO::PARAM_LOB);
        }
        foreach ($values as $id => $data) {
            $stmt->execute();
        }
        foreach ($conn->query('SELECT id, data FROM t')->fetchAll(\PDO::FETCH_NUM) as $r) { echo implode('=', $r), "\n"; }
        return $failed;
    }
}
var_dump((new Ad(new DM()))->doSave(['a' => 1, 'b' => 'x'], 0));
