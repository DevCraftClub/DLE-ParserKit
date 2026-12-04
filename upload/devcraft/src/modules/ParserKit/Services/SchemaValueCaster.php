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
			'int'      => $this->castInt($value),
			'float'    => $this->castFloat($value),
			'bool'     => $this->castBool($value),
			'date'     => $this->castDate($value, FALSE),
			'datetime' => $this->castDate($value, TRUE),
			'list'     => $this->castList($value),
			'object'   => is_array($value) ? $value : [],
			default    => $this->castString($value),
		};
	}

	private function castString(mixed $value): string {
		if ($value === NULL) {
			return '';
		}

		if (is_bool($value)) {
			return $value ? '1' : '0';
		}

		if (is_scalar($value)) {
			return trim((string) $value);
		}

		return '';
	}

	private function castInt(mixed $value): ?int {
		if ($value === NULL || $value === '') {
			return NULL;
		}

		if (is_int($value)) {
			return $value;
		}

		if (is_numeric($value)) {
			return (int) $value;
		}

		if (is_string($value) && preg_match('/^(-?\d{4})-\d{2}-\d{2}/', trim($value), $match) === 1) {
			return (int) $match[1];
		}

		return NULL;
	}

	private function castFloat(mixed $value): ?float {
		if ($value === NULL || $value === '') {
			return NULL;
		}

		if (is_float($value) || is_int($value)) {
			return (float) $value;
		}

		if (is_numeric($value)) {
			return (float) $value;
		}

		return NULL;
	}

	private function castBool(mixed $value): bool {
		if (is_bool($value)) {
			return $value;
		}

		if ($value === NULL) {
			return FALSE;
		}

		$normalized = strtolower(trim((string) $value));

		return in_array($normalized, ['1', 'true', 'yes', 'on', 'да'], TRUE);
	}

	private function castDate(mixed $value, bool $withTime): ?DateTimeImmutable {
		if ($value instanceof DateTimeImmutable) {
			return $value;
		}

		if ($value instanceof \DateTimeInterface) {
			return DateTimeImmutable::createFromInterface($value);
		}

		if ($value === NULL || $value === '') {
			return NULL;
		}

		return self::parseDateString(trim((string) $value), $withTime);
	}

	/**
	 * Гибкий разбор даты для каста схемы и фильтра Twig |date.
	 * В т.ч. формат доноров вроде Oct/11/2019 (M/d/Y).
	 */
	public static function parseDateString(string $str, bool $withTime = TRUE): ?DateTimeImmutable {
		$str = trim($str);

		if ($str === '') {
			return NULL;
		}

		// Список форматов доноров шире, чем createFromFormat с одним шаблоном.
		$formats = [
			'!Y-m-d H:i:s',
			'!Y-m-d\TH:i:sP',
			'!Y-m-d\TH:i:s',
			'!Y-m-d H:i',
			'!Y-m-d',
			'!d.m.Y H:i:s',
			'!d.m.Y H:i',
			'!d.m.Y',
			'!M/d/Y H:i:s',
			'!M/d/Y H:i',
			'!M/d/Y',
			'!M j Y',
			'!F j Y',
		];

		foreach ($formats as $format) {
			if (!$withTime && str_contains($format, 'H')) {
				continue;
			}

			$dt = DateTimeImmutable::createFromFormat($format, $str);

			if ($dt === FALSE) {
				continue;
			}

			$errors = DateTimeImmutable::getLastErrors();

			if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
				continue;
			}

			return $dt;
		}

		$ts = strtotime($str);

		if ($ts === FALSE && preg_match('/^[A-Za-z]{3,}\/\d{1,2}\/\d{4}/', $str) === 1) {
			$ts = strtotime(str_replace('/', ' ', $str));
		}

		if ($ts === FALSE) {
			return NULL;
		}

		return (new DateTimeImmutable())->setTimestamp($ts);
	}

	/**
	 * @return list<mixed>
	 */
	private function castList(mixed $value): array {
		if (is_array($value)) {
			return array_is_list($value) ? array_values($value) : [$value];
		}

		if ($value === NULL || $value === '') {
			return [];
		}

		$parts = array_map('trim', explode(',', (string) $value));

		return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
	}

}
