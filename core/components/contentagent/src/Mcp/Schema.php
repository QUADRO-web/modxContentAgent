<?php

namespace ContentAgent\Mcp;

use ContentAgent\AgentException;

/**
 * Prüft Werkzeug-Eingaben gegen den Teil von JSON Schema, den die Werkzeuge verwenden.
 * Eindeutige Typfehler von Sprachmodellen („12“ statt 12, JSON als Text) werden umgewandelt.
 */
final class Schema
{
    public static function check(array $schema, mixed $value, string $path = ''): mixed
    {
        $name = $path === '' ? 'Die Eingabe' : $path;
        $type = $schema['type'] ?? null;
        if (in_array($type, ['array', 'object'], true) && is_string($value) && preg_match('/^\s*[\[{]/', $value)) {
            $value = json_decode($value, true) ?? $value;
        }
        switch ($type) {
            case 'string':
                if (is_int($value) || is_float($value)) {
                    $value = (string) $value;
                }
                is_string($value) || self::fail($name . ' muss ein Text sein.');
                break;
            case 'integer':
                if ((is_string($value) && preg_match('/^-?\d{1,18}$/', $value)) || (is_float($value) && floor($value) === $value && abs($value) < 2 ** 53)) {
                    $value = (int) $value;
                }
                is_int($value) || self::fail($name . ' muss eine ganze Zahl sein.');
                break;
            case 'boolean':
                if ($value === 'true' || $value === 'false') {
                    $value = $value === 'true';
                }
                is_bool($value) || self::fail($name . ' muss true oder false sein.');
                break;
            case 'array':
                is_array($value) && array_is_list($value) || self::fail($name . ' muss eine Liste sein.');
                if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
                    self::fail($name . ' darf höchstens ' . $schema['maxItems'] . ' Einträge haben.');
                }
                foreach (isset($schema['items']) ? $value : [] as $i => $item) {
                    $value[$i] = self::check($schema['items'], $item, $path . '[' . $i . ']');
                }
                break;
            case 'object':
                is_array($value) && ($value === [] || !array_is_list($value)) || self::fail($name . ' muss ein Objekt sein.');
                $properties = (array) ($schema['properties'] ?? []);
                foreach ($schema['required'] ?? [] as $key) {
                    array_key_exists($key, $value) || self::fail(ltrim($path . '.' . $key, '.') . ' fehlt.');
                }
                foreach ($value as $key => $item) {
                    if (isset($properties[$key])) {
                        if ($item === null && !in_array($key, $schema['required'] ?? [], true)) {
                            unset($value[$key]); // null heißt „nicht angegeben“
                            continue;
                        }
                        $value[$key] = self::check($properties[$key], $item, ltrim($path . '.' . $key, '.'));
                    } elseif (($schema['additionalProperties'] ?? true) === false) {
                        throw AgentException::invalid('Unbekannte Angabe: ' . ltrim($path . '.' . $key, '.') . '.', ['allowed' => array_keys($properties)]);
                    }
                }
                break;
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            throw AgentException::invalid($name . ' hat einen unbekannten Wert.', ['allowed' => $schema['enum']]);
        }
        if ((isset($schema['minimum']) && $value < $schema['minimum']) || (isset($schema['maximum']) && $value > $schema['maximum'])) {
            self::fail($name . ' liegt außerhalb des erlaubten Bereichs.');
        }

        return $value;
    }

    private static function fail(string $message): never
    {
        throw AgentException::invalid($message);
    }
}
