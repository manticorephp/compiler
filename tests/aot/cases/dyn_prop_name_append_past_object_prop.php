<?php
// `$this->{$cond ? 'a' : 'b'}[] = v`: the front end expands the name over every property, one of them holds a non-ArrayAccess interface object
interface Conn { public function id(): int; }
class SqliteConn implements Conn { public function id(): int { return 1; } }
class PgConn implements Conn { public function id(): int { return 2; } }
class Q {
    public bool $unions = false;
    public array $orders = [];
    public array $unionOrders = [];
    public ?Conn $connection = null;
    public function __construct(Conn $c) { $this->connection = $c; }
    public function orderBy(string $col, string $dir): static {
        $this->{$this->unions ? 'unionOrders' : 'orders'}[] = ['column' => $col, 'direction' => $dir];
        return $this;
    }
}
$q = (new Q(new SqliteConn))->orderBy('id', 'asc')->orderBy('n', 'desc');
$q->unions = true;
$q->orderBy('u', 'asc');
echo count($q->orders), ' ', count($q->unionOrders), ' ', (new Q(new PgConn))->connection->id(), "\n";
