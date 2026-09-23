<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DateTimeImmutable;

/**
 * Приведение значений полей схемы к типам для Twig-контекста.
 */
final class SchemaValueCaster {

	/**
	 * @param   list<string>|array<string, mixed>  $value
	 */
	public function cast(mixed $value, string $dataType): mixed {
		return match ($dataType) {
			'int'                 => $this->castInt($value),
			'float'               => $this->castFloat($value),
			'bool'                => $this->castBool($value),
			'date'                => $this->castDate($value, false),
			'datetime'            => $this->castDate($value, true),
			'list'                => $this->castList($value),
			'object'              => is_array($value)? $value : [],
			default               => $this->castString($value),
		};
	}

	private function castString(mixed $value): string {
		if($value === NULL) {
			return '';
		}

		if(is_bool($value)) {
			return $value? '1' : '0';
		}

		if(is_scalar($value)) {
			return trim((string) $value);
		}

		return '';
	}

	private function castInt(mixed $value): ?int {
		if($value === NULL || $value === '') {
			return NULL;
		}

		if(is_int($value)) {
			return $value;
		}

		if(is_numeric($value)) {
			return (int) $value;
		}

		if(is_string($value) && preg_match('/^(-?\d{4})-\d{2}-\d{2}/', trim($value), $match) === 1) {
			return (int) $match[1];
		}

		return NULL;
	}

	private function castFloat(mixed $value): ?float {
		if($value === NULL || $value === '') {
			return NULL;
		}

		if(is_float($value) || is_int($value)) {
			return (float) $value;
		}

		if(is_numeric($value)) {
			return (float) $value;
		}

		return NULL;
	}

	private function castBool(mixed $value): bool {
		if(is_bool($value)) {
			return $value;
		}

		if($value === NULL) {
			return false;
		}

		$normalized = strtolower(trim((string) $value));

		return in_array($normalized, ['1', 'true', 'yes', 'on', 'да'], true);
	}

	private function castDate(mixed $value, bool $withTime): ?DateTimeImmutable {
		if($value instanceof DateTimeImmutable) {
			return $value;
		}

		if($value === NULL || $value === '') {
			return NULL;
		}

		$str = trim((string) $value);

		if($str === '') {
			return NULL;
		}

		$formats = $withTime
			? ['!Y-m-d H:i:s', '!Y-m-d\TH:i:sP', '!Y-m-d H:i', '!d.m.Y H:i:s', '!d.m.Y H:i']
			: ['!Y-m-d', '!d.m.Y'];

		foreach($formats as $format) {
			$dt = DateTimeImmutable::createFromFormat($format, $str);

			if($dt !== false) {
				return $dt;
			}
		}

		$ts = strtotime($str);

		if($ts !== false) {
			return (new DateTimeImmutable())->setTimestamp($ts);
		}

		return NULL;
	}

	/**
	 * @return list<mixed>
	 */
	private function castList(mixed $value): array {
		if(is_array($value)) {
			return array_is_list($value)? array_values($value) : [$value];
		}

		if($value === NULL || $value === '') {
			return [];
		}

		$parts = array_map('trim', explode(',', (string) $value));

		return array_values(array_filter($parts, static fn(string $part): bool => $part !== ''));
	}

}
