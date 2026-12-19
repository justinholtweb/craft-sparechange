<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Models\Concerns;

use ReflectionClass;
use ReflectionNamedType;

/**
 * Makes posted and project-config values fit typed properties.
 *
 * Laravel's `ConvertEmptyStringsToNull` middleware turns a cleared text field into `null` before
 * Craft assigns it, and a cleared number field posts `''`. A blank string property becomes `''`,
 * a blank int keeps its default, and a string bool (`'1'`, `'on'`) becomes a bool.
 */
trait NormalizesInput
{
    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected static function normalizeInput(array $values): array
    {
        $class = new ReflectionClass(static::class);

        foreach ($values as $name => $value) {
            if (! is_string($name) || ! $class->hasProperty($name)) {
                continue;
            }

            $type = $class->getProperty($name)->getType();

            if (! $type instanceof ReflectionNamedType || $type->allowsNull()) {
                continue;
            }

            switch ($type->getName()) {
                case 'string':
                    if ($value === null) {
                        $values[$name] = '';
                    } elseif (is_scalar($value)) {
                        $values[$name] = (string) $value;
                    }
                    break;
                case 'int':
                    if ($value === '' || $value === null) {
                        unset($values[$name]);
                    } elseif (is_numeric($value)) {
                        $values[$name] = (int) $value;
                    }
                    break;
                case 'bool':
                    if (is_string($value)) {
                        $values[$name] = in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true);
                    } elseif ($value === null) {
                        $values[$name] = false;
                    } else {
                        $values[$name] = (bool) $value;
                    }
                    break;
                case 'array':
                    if ($value === '' || $value === null) {
                        $values[$name] = [];
                    } elseif (! is_array($value)) {
                        $values[$name] = (array) $value;
                    }
                    break;
            }
        }

        return $values;
    }
}
