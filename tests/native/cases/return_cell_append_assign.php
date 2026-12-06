<?php
interface Node2 { public function fin(array $v): mixed; }
class AN implements Node2 { public function fin(array $v): mixed { return $v; } }
class Proc { public function pc(Node2 $t, array $c): array { return $this->process($t, $c); }
  public function process(Node2 $t, array $configs): array { $cur = []; foreach ($configs as $c) { $cur = array_merge($cur, $c); } return $t->fin($cur); } }
abstract class Ext {
    private array $processed = [];
    final protected function pc(Node2 $t, array $configs): array {
        $p = new Proc();
        return $this->processed[] = $p->pc($t, $configs);
    }
    public function processed(): array { return $this->processed; }
}
final class FE extends Ext {
    public function load(array $configs): void {
        $config = $this->pc(new AN, $configs);
        echo json_encode($config['t']), count($this->processed()), "\n";
    }
}
(new FE)->load([['t' => 1], ['u' => 2]]);
