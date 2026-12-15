<?php
// #895: FETCH_CLASS and fetchObject must initialize each row only once.
final class Row
{
    public static int $ctors = 0;
    public ?int $a = null;

    public function __construct()
    {
        self::$ctors++;
        echo $this->a ?? 'unset', "\n";
    }
}
$pdo = new PDO('sqlite::memory:');
$pdo->exec('create table t (a int)');
$pdo->exec('insert into t values (4)');
$rows = $pdo->query('select a from t')->fetchAll(PDO::FETCH_CLASS, Row::class);
echo count($rows), ' ', Row::$ctors, "\n";
$rows = $pdo->query('select a from t')->fetchAll(PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE, Row::class);
echo $rows[0]->a, ' ', Row::$ctors, "\n";
$row = $pdo->query('select a from t')->fetchObject(Row::class);
echo $row->a, ' ', Row::$ctors, "\n";

abstract class AbstractRow {}
try {
    $pdo->query('select a from t')->fetchObject(AbstractRow::class);
} catch (Error $error) {
    echo $error->getMessage(), "\n";
}
