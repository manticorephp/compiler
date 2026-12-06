<?php
// PDO::FETCH_CLASS runs the constructor twice (once by `new $cls()`, again by the explicit __construct call)
// issue: #895
final class Row
{
    public static int $ctors = 0;
    public $a;

    public function __construct() { self::$ctors++; }
}
$pdo = new PDO('sqlite::memory:');
$pdo->exec('create table t (a int)');
$pdo->exec('insert into t values (4)');
$rows = $pdo->query('select a from t')->fetchAll(PDO::FETCH_CLASS, Row::class);
echo count($rows), ' ', Row::$ctors, "\n";
