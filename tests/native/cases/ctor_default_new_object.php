<?php
// a constructor whose omitted arguments default to `new Z()` and `[]` (an enum-array parameter), reached by classes picked at run
// time (PDO fetch class, no argument written)
enum Level: int { case Low = 1; case High = 2; }
final class Z
{
    public function __construct(public int $n = 7) {}
}
final class Gz
{
    public $a;
    private array $map = [5 => Level::Low];

    public function __construct(private Z $z = new Z(), public string $tag = 'gz', array $map = []) {
        if ($map) {
            $this->map = $map;
        }
    }

    public function show(): string { return $this->tag . ':' . $this->z->n . ':' . $this->a . ':' . count($this->map); }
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
echo (new $c(new Z(1), 'x', [1 => Level::High, 2 => Level::Low]))->show(), "\n";
