<?php
// a recursive method appending its own vec-of-vec result and a vec of a cell to one local segfaults (types the local three ways)
// issue: #871
final class Builder {}
final class G {
    private function edges(string $id, array $arguments): array {
        $edges = [];
        foreach ($arguments as $argument) {
            if ($argument instanceof Builder) {
                $edges[] = $this->edges($id, []);
            }
            $edges[] = [$argument];
        }
        return $edges;
    }
    public function run(array $a): array { return $this->edges('x', $a); }
}
echo json_encode((new G())->run(['%kernel.debug%', 'plain', 3])), "\n";
