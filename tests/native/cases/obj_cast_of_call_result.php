<?php
// `(object)` of a method call's object result (Laravel's DatabaseSessionHandler::read: `(object) $query->find($id)`), and of null
class Query {
    public function __construct(private bool $hit) {}
    public function find(string $id): ?stdClass {
        if (!$this->hit) {
            return null;
        }
        $o = new stdClass();
        $o->payload = base64_encode('data:' . $id);
        return $o;
    }
}
class Handler {
    public function __construct(private Query $q) {}
    public function read(string $id): string|false {
        $session = (object) $this->q->find($id);
        if (isset($session->payload)) {
            return base64_decode($session->payload);
        }
        return '';
    }
}
var_dump((new Handler(new Query(true)))->read('abc'));
var_dump((new Handler(new Query(false)))->read('abc'));
$o = (object) (new Query(false))->find('x');
var_dump(get_class($o), count((array) $o));
for ($i = 0; $i < 3; $i++) {
    $s = (object) (new Query(true))->find((string)$i);
    echo $s->payload, "\n";
}
