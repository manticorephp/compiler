<?php
class A {
    /** @return array<string,bool> */
    protected function parse(string $h): array { return ['x' => true, $h => false]; }
}
class B extends A {
    private const D = ['' => ['no-cache' => true], 'a' => ['b' => true]];
    /** @return array<string,bool> */
    protected function parse(string $h): array {
        return self::D[$h] ?? parent::parse($h);
    }
    public function go(string $h) { $r = []; foreach ([$h, 'a'] as $k) { $r[] = count($this->parse($k)); } return $r; }
    public function keys(string $h): string { return implode(',', array_keys($this->parse($h))); }
}
$o = new B;
echo json_encode($o->go('q')), $o->keys('a'), $o->keys('zz'), "\n";
