<?php
final class PB
{
    private array $types = [];
    private array $unused = [];
    public function set(array $t): void { $this->types = $t; }
    /** @return string[][] */
    public function getTypes(): array { return $this->types; }
    public function getUnused(): array { return $this->unused; }
}
final class Pass
{
    public function run(PB $pb): void
    {
        $types = $pb->getTypes();
        foreach ($pb->getTypes() + $pb->getUnused() as $env => $list) {
            echo $env, ': ', implode(',', $this->values((string) $env, $types)), "\n";
        }
    }
    /** @param array<string, list<string>> $envTypes */
    private function values(string $env, array $envTypes): array
    {
        return $envTypes[$env] ?? ['none'];
    }
}
$pb = new PB();
$pb->set(['int' => ['int'], 'csv' => ['array'], 'str' => ['string', 'int']]);
(new Pass())->run($pb);
