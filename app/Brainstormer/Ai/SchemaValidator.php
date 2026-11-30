<?php

namespace App\Brainstormer\Ai;

/**
 * Walidator podzbioru JSON Schema używanego w resources/ai/schemas: type (object/array/string/integer/number/boolean/null
 * albo lista typów), minimum/maximum, pattern, properties, required, additionalProperties: false, enum, minLength/maxLength, minItems/maxItems, items.
 * Zwraca listę błędów (ścieżka: opis); pusta lista = zgodność.
 */
class SchemaValidator
{
	public static function validate(mixed $value, array $schema, string $path = '$'): array
	{
		$errors = [];

		if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
			return ["{$path}: wartość spoza dozwolonej listy"];
		}

		$type = $schema['type'] ?? null;

		if ($type !== null && ! array_filter((array) $type, fn ($t) => self::isType($value, $t))) {
			return ["{$path}: oczekiwano typu " . implode('|', (array) $type)];
		}

		$type = is_array($type) ? self::typeOf($value) : $type;

		if (($type === 'number' || $type === 'integer') && ((isset($schema['minimum']) && $value < $schema['minimum']) || (isset($schema['maximum']) && $value > $schema['maximum']))) {
			$errors[] = "{$path}: wartość poza zakresem";
		}

		if ($type === 'string') {
			$len = mb_strlen($value);

			if (isset($schema['minLength']) && $len < $schema['minLength']) {
				$errors[] = "{$path}: za krótki tekst";
			}

			if (isset($schema['maxLength']) && $len > $schema['maxLength']) {
				$errors[] = "{$path}: za długi tekst";
			}

			if (isset($schema['pattern']) && ! preg_match('/' . str_replace('/', '\\/', $schema['pattern']) . '/u', $value)) {
				$errors[] = "{$path}: niepoprawny format";
			}
		}

		if ($type === 'array') {
			if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
				$errors[] = "{$path}: za mało elementów";
			}

			if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
				$errors[] = "{$path}: za dużo elementów";
			}

			if (isset($schema['items'])) {
				foreach ($value as $i => $item) {
					array_push($errors, ...self::validate($item, $schema['items'], "{$path}[{$i}]"));
				}
			}
		}

		if ($type === 'object') {
			foreach ($schema['required'] ?? [] as $key) {
				if (! array_key_exists($key, $value)) {
					$errors[] = "{$path}.{$key}: brak wymaganego pola";
				}
			}

			$properties = $schema['properties'] ?? [];

			foreach ($value as $key => $item) {
				if (! isset($properties[$key])) {
					if (($schema['additionalProperties'] ?? true) === false) {
						$errors[] = "{$path}.{$key}: pole niedozwolone przez schemat";
					}

					continue;
				}

				array_push($errors, ...self::validate($item, $properties[$key], "{$path}.{$key}"));
			}
		}

		return array_slice($errors, 0, 20);
	}

	private static function typeOf(mixed $value): string
	{
		return match (true) {
			$value === null => 'null',
			is_int($value) || is_float($value) => 'number',
			is_string($value) => 'string',
			is_bool($value) => 'boolean',
			is_array($value) && $value !== [] && ! array_is_list($value) => 'object',
			default => 'array',
		};
	}

	private static function isType(mixed $value, string $type): bool
	{
		return match ($type) {
			'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
			'array' => is_array($value) && array_is_list($value),
			'string' => is_string($value),
			'integer' => is_int($value),
			'number' => is_int($value) || is_float($value),
			'boolean' => is_bool($value),
			'null' => $value === null,
			default => false,
		};
	}
}
