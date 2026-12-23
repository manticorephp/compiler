<?php
// PDO::FETCH_CLASS with the class name only in a variable finds the class.
#[AllowDynamicProperties] class R0 { public $id; public string $name = ''; }
$pdo = new PDO('sqlite::memory:');
$pdo->exec('create table t (id integer, name text)');
$pdo->exec("insert into t values (1, 'a')");
foreach ([R0::class] as $c) {
    foreach ($pdo->query('select id, name from t')->fetchAll(PDO::FETCH_CLASS, $c) as $r) { echo $r->id, $r->name, "\n"; }
}
