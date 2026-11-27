<?php

// The schema rule of a database: checking a schema, checking a record against it (values only, no files)

namespace noneDB\Internal\Rules;

use noneDB\Internal\Query\Values;

use function array_is_list, array_key_exists, array_keys, array_merge, count, implode, in_array, is_array, is_bool,
is_finite, is_float, is_int, is_string, preg_match, preg_match_all, preg_replace, var_export;

/**
 * A schema (docs/API.md "setRules()"): ['required' => [paths], 'fields' => [path => constraints], 'additional' =>
 * bool]. Constraints: type (a name or a list of them), enum, min, max, minLength, maxLength, minItems, maxItems,
 * pattern. Paths as Values::fieldValue() reads them.
 * @internal
 */
final class Schema
{
    private const MEMBERS = ['required', 'fields', 'additional'];
    private const CONSTRAINTS = ['type', 'enum', 'min', 'max', 'minLength', 'maxLength', 'minItems', 'maxItems', 'pattern'];

    /**
     * Check a schema setRules() was given
     * @throws \InvalidArgumentException naming what is wrong
     */
    public static function check($schema): void
    {
        if (!is_array($schema)) {
            throw new \InvalidArgumentException('noneDB: a schema must be an array');
        }
        foreach (array_keys($schema) as $member) {
            if (!in_array($member, self::MEMBERS, true)) {
                throw new \InvalidArgumentException("noneDB: unknown schema member '{$member}' (the members are: " . implode(', ', self::MEMBERS) . ')');
            }
        }
        if (array_key_exists('required', $schema)) {
            if (!is_array($schema['required']) || !array_is_list($schema['required'])) {
                throw new \InvalidArgumentException("noneDB: the schema's 'required' must be a list of fields");
            }
            foreach ($schema['required'] as $path) {
                self::checkPath($path, 'required');
            }
        }
        if (array_key_exists('fields', $schema)) {
            if (!is_array($schema['fields'])) {
                throw new \InvalidArgumentException("noneDB: the schema's 'fields' must map fields to their constraints");
            }
            foreach ($schema['fields'] as $path => $constraints) {
                self::checkPath($path, 'fields');
                self::checkConstraints((string)$path, $constraints);
            }
        }
        if (array_key_exists('additional', $schema) && !is_bool($schema['additional'])) {
            throw new \InvalidArgumentException("noneDB: the schema's 'additional' must be true or false");
        }
    }

    private static function checkPath($path, string $member): void
    {
        if (!is_string($path) || $path === '' || $path === 'key') {
            throw new \InvalidArgumentException("noneDB: the schema's '{$member}' names a field that can't be checked: " . var_export($path, true));
        }
    }

    private static function checkConstraints(string $path, $constraints): void
    {
        if (!is_array($constraints)) {
            throw new \InvalidArgumentException("noneDB: the constraints of '{$path}' must be an array");
        }
        foreach ($constraints as $name => $value) {
            if (!in_array($name, self::CONSTRAINTS, true)) {
                throw new \InvalidArgumentException("noneDB: unknown constraint '{$name}' of '{$path}' (the constraints are: " . implode(', ', self::CONSTRAINTS) . ')');
            }
            $valid = true;
            switch ($name) {
                case 'type':
                    $types = is_array($value) ? $value : [$value];
                    $valid = $types !== [] && array_is_list($types);
                    foreach ($types as $type) {
                        $valid = $valid && in_array($type, Values::TYPES, true);
                    }
                    break;
                case 'enum':
                    $valid = is_array($value) && $value !== [] && array_is_list($value);
                    break;
                case 'min':
                case 'max':
                    $valid = is_int($value) || (is_float($value) && is_finite($value));
                    break;
                case 'pattern':
                    $valid = is_string($value) && $value !== '' && @preg_match(self::regex($value), '') !== false;
                    break;
                default: // lengths and counts
                    $valid = is_int($value) && $value >= 0;
            }
            if (!$valid) {
                throw new \InvalidArgumentException("noneDB: invalid {$name} of '{$path}'");
            }
        }
        foreach ([['min', 'max'], ['minLength', 'maxLength'], ['minItems', 'maxItems']] as [$low, $high]) {
            if (isset($constraints[$low], $constraints[$high]) && $constraints[$low] > $constraints[$high]) {
                throw new \InvalidArgumentException("noneDB: the {$low} of '{$path}' is above its {$high}");
            }
        }
    }

    /**
     * A pattern's regex: the body, case-sensitive, UTF-8 (the delimiter escaped where the body has it unescaped)
     */
    private static function regex(string $pattern): string
    {
        return '~' . preg_replace('/\\\\.(*SKIP)(*FAIL)|~/s', '\\~', $pattern) . '~u';
    }

    /**
     * Why a record breaks the schema (the first rule it breaks: required fields in order, then the fields in schema
     * order, constraint by constraint, then fields not allowed), or null
     */
    public static function violation(array $schema, array $record): ?string
    {
        foreach ($schema['required'] ?? [] as $path) {
            Values::fieldValue($record, $path, $found);
            if (!$found) {
                return "'{$path}' is required";
            }
        }
        foreach ($schema['fields'] ?? [] as $path => $c) {
            $value = Values::fieldValue($record, $path, $found);
            if (!$found) {
                continue;
            }
            if (isset($c['type'])) {
                $types = is_array($c['type']) ? $c['type'] : [$c['type']];
                if (!Values::hasType($value, $types)) {
                    return "'{$path}' must be of type " . implode('|', $types);
                }
            }
            if (isset($c['enum']) && !in_array($value, $c['enum'], true)) {
                return "'{$path}' must be one of the allowed values";
            }
            if (is_int($value) || is_float($value)) {
                if (isset($c['min']) && $value < $c['min']) {
                    return "'{$path}' must be at least " . $c['min'];
                }
                if (isset($c['max']) && $value > $c['max']) {
                    return "'{$path}' must be at most " . $c['max'];
                }
            } elseif (is_string($value)) {
                $length = (int)preg_match_all('/./su', $value);
                if (isset($c['minLength']) && $length < $c['minLength']) {
                    return "'{$path}' must be at least {$c['minLength']} characters";
                }
                if (isset($c['maxLength']) && $length > $c['maxLength']) {
                    return "'{$path}' must be at most {$c['maxLength']} characters";
                }
                if (isset($c['pattern']) && !Values::regexMatch(self::regex($c['pattern']), $value)) {
                    return "'{$path}' must match the pattern";
                }
            } elseif (is_array($value)) {
                if (isset($c['minItems']) && count($value) < $c['minItems']) {
                    return "'{$path}' must have at least {$c['minItems']} items";
                }
                if (isset($c['maxItems']) && count($value) > $c['maxItems']) {
                    return "'{$path}' must have at most {$c['maxItems']} items";
                }
            }
        }
        if (($schema['additional'] ?? true) === false) {
            $allowed = [];
            foreach (array_merge($schema['required'] ?? [], array_keys($schema['fields'] ?? [])) as $path) {
                $segments = Values::pathSegments($path);
                $allowed[$segments === null ? (string)$path : $segments[0]] = true;
            }
            foreach (array_keys($record) as $field) {
                if ($field !== 'key' && !isset($allowed[$field])) {
                    return "'{$field}' is not allowed";
                }
            }
        }
        return null;
    }
}
