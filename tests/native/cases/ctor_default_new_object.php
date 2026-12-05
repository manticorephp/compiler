<?php
// a constructor whose omitted argument defaults to `new Z()`, reached by classes picked at run time (PDO fetch class, no argument written)
final class Z
{
    public function __construct(public int $n = 7) {}
}
final class Gz
{
    public $a;

    public function __construct(private Z $z = new Z(), public string $tag = 'gz') {}

    public function show(): string { return $this->tag . ':' . $this->z->n . ':' . $this->a; }
}
$pdo = new PDO('sqlite::memory:');
$pdo->exec('create table t (a int)');
$pdo->exec('insert into t values (4), (5)');
$st = $pdo->query('select a from t');
foreach ($st->fetchAll(PDO::FETCH_CLASS, Gz::class) as $o) {
    echo $o->show(), "\n";
}
$c = 'Gz';
echo (new $c)->show(), "\n";
