<?php
// $this->{$name}[$k][] = v creating a dynamic property of an #[AllowDynamicProperties] class (AttributeAutoconfigurationPass)
#[\AllowDynamicProperties]
final class Pass {
    private array $classAttributeConfigurators = [];
    private array $methodAttributeConfigurators = [];
    public function process(array $configs): array {
        foreach ($configs as $attributeName => [$callable, $types]) {
            foreach (['Class', 'Method', 'Property', 'Parameter'] as $symbol) {
                if (['Reflector'] === $types || \in_array('Reflection' . $symbol, $types, true)) {
                    $this->{lcfirst($symbol) . 'AttributeConfigurators'}[$attributeName][] = $callable;
                }
            }
        }
        return [array_keys($this->propertyAttributeConfigurators ?? []), array_keys($this->classAttributeConfigurators), array_keys($this->methodAttributeConfigurators), count($this->methodAttributeConfigurators['B'] ?? [])];
    }
}
echo json_encode((new Pass())->process(['A' => ['f', ['ReflectionClass']], 'B' => ['g', ['ReflectionMethod', 'ReflectionClass']], 'C' => ['h', ['ReflectionMethod', 'ReflectionProperty']], 'D' => ['i', ['ReflectionProperty']]])), "\n";
