<?php

namespace MaxBeckers\YamlParser\Tests\Support;

final class ValueGraphComparison
{
    /** @var \SplObjectStorage<\ArrayObject, \ArrayObject> */
    private \SplObjectStorage $forward;
    /** @var \SplObjectStorage<\ArrayObject, \ArrayObject> */
    private \SplObjectStorage $reverse;

    public function __construct()
    {
        $this->forward = new \SplObjectStorage();
        $this->reverse = new \SplObjectStorage();
    }

    public function difference(mixed $expected, mixed $actual, string $path = '$'): ?string
    {
        if ($expected instanceof \ArrayObject) {
            if (!$actual instanceof \ArrayObject) {
                return "{$path}: expected ArrayObject, got " . get_debug_type($actual);
            }
            if ($this->forward->offsetExists($expected)) {
                return $this->forward[$expected] === $actual ? null : "{$path}: shared identity was lost";
            }
            if ($this->reverse->offsetExists($actual)) {
                return "{$path}: distinct collections were merged";
            }
            $this->forward[$expected] = $actual;
            $this->reverse[$actual] = $expected;
            $expected = $expected->getArrayCopy();
            $actual = $actual->getArrayCopy();
        }

        if (is_array($expected)) {
            if (!is_array($actual) || array_keys($expected) !== array_keys($actual)) {
                return "{$path}: collection type or keys differ";
            }
            foreach ($expected as $key => $value) {
                $difference = $this->difference($value, $actual[$key], $path . '[' . var_export($key, true) . ']');
                if ($difference !== null) {
                    return $difference;
                }
            }

            return null;
        }
        if (is_float($expected) && is_nan($expected)) {
            return is_float($actual) && is_nan($actual) ? null : "{$path}: NaN differs";
        }
        if (is_float($expected) && $expected === 0.0 && is_float($actual) && $actual === 0.0) {
            return fdiv(1.0, $expected) === fdiv(1.0, $actual) ? null : "{$path}: zero sign differs";
        }

        return $expected === $actual ? null : "{$path}: values or scalar types differ";
    }
}
