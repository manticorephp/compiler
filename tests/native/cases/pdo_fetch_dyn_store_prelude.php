<?php
// php's PDO fetch paths (prelude code) store `$o->$column = $value;`: the shared helper must serve them (stdlib.md §85).
class Row { public $id; public string $name = ''; }
#[AllowDynamicProperties]
class Dyn { public $id; }
$pdo = new PDO('sqlite::memory:');
$pdo->exec('create table t (id integer, name text, extra text)');
$pdo->exec("insert into t values (1, 'a', 'x'), (2, 'b', 'y')");
$st = $pdo->query('select id, name, extra from t');
foreach ($st->fetchAll(PDO::FETCH_CLASS, 'Dyn') as $r) { echo $r->id, $r->name, $r->extra, "\n"; }
$st = $pdo->query('select id, name from t');
$o = $st->fetchObject('Row');
echo $o->id, $o->name, "\n";
$st = $pdo->query('select id, name, extra from t');
$o = $st->fetch(PDO::FETCH_OBJ);
echo $o->id, $o->name, $o->extra, "\n";
$st = $pdo->query('select id, name, extra from t');
foreach ($st->fetchAll(PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE, 'Dyn') as $r) { echo $r->id, $r->name, $r->extra, "\n"; }
