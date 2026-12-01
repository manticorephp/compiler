<?php
// an object narrowed by instanceof into an inherited string parameter is not converted by __toString (wrong values)
// issue: #872
final class Parameter { public function __construct(private string $id) {} public function __toString(): string { return $this->id; } }
interface CI { public function hasParameter(string $name): bool; }
class Container implements CI { public function hasParameter(string $name): bool { return $name === 'kernel.debug'; } public function getParameter(string $name): string { return 'v:' . $name; } }
class Builder extends Container {}
abstract class Dumper { public function __construct(protected Builder $container) {} }
final class Graph extends Dumper {
    private function edges(string $id, array $arguments, bool $required): array {
        $edges = [];
        foreach ($arguments as $argument) {
            if ($argument instanceof Parameter) {
                $argument = $this->container->hasParameter($argument) ? $this->container->getParameter($argument) : null;
            } elseif (\is_string($argument) && preg_match('/^%([^%]+)%$/', $argument, $match)) {
                $argument = $this->container->hasParameter($match[1]) ? $this->container->getParameter($match[1]) : null;
            }
            if (false) {
                $edges[] = $this->edges($id, [], $required);
            }
            $edges[] = [$argument];
        }
        return $edges;
    }
    public function run(array $a): array { return $this->edges('x', $a, true); }
}
echo json_encode((new Graph(new Builder()))->run([new Parameter('kernel.debug'), new Parameter('x'), '%kernel.debug%', 'plain'])), "\n";
