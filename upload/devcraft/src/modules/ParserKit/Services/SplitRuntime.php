<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

/**
 * Разбор и склейка кусков для Twig-тега {% split %}.
 */
final class SplitRuntime {

	/**
	 * @param   array<string, mixed>  $context
	 */
	public static function format(
		mixed   $value,
		string  $by,
		int     $start,
		?int    $end,
		?string $as,
		array   $context,
	): string {
		$raw = self::stringify($value);

		if ($raw === '') {
			return '';
		}

		$by    = $by !== '' ? $by : ',';
		$parts = array_map(trim(...), explode($by, $raw));
		$count = count($parts);

		if ($start < 0) {
			$start = 0;
		}

		if ($start >= $count) {
			return '';
		}

		if ($end === NULL) {
			$slice = array_slice($parts, $start);
		} elseif ($end === $start) {
			$slice = [$parts[$start]];
		} else {
			$length = max(0, $end - $start + 1);
			$slice  = array_slice($parts, $start, $length);
		}

		$target  = (string) ($context['_pk_target'] ?? '');
		$xfields = $context['_pk_xfields'] ?? [];

		if (!is_array($xfields)) {
			$xfields = [];
		}

		$type    = self::resolveType($as, $target, $xfields);
		$meta    = self::metaFor($target, $xfields);
		$coerced = [];

		foreach ($slice as $piece) {
			if ($piece === '') {
				continue;
			}

			$coerced[] = self::coercePiece($piece, $type, $meta);
		}

		if ($coerced === []) {
			return '';
		}

		return implode(self::joinSeparator($type, $meta), $coerced);
	}

	/**
	 * @param   array<string, mixed>  $xfields
	 */
	private static function resolveType(?string $as, string $target, array $xfields): string {
		$as = $as !== NULL ? strtolower(trim($as)) : '';

		if (in_array($as, ['text', 'date', 'image', 'file'], TRUE)) {
			return $as;
		}

		$meta      = self::metaFor($target, $xfields);
		$fieldType = strtolower((string) ($meta['type'] ?? $meta['typefield'] ?? ''));

		return match ($fieldType) {
			'date'                   => 'date',
			'image', 'imagegalery'   => 'image',
			'file', 'video', 'audio' => 'file',
			default                  => 'text',
		};
	}

	/**
	 * @param   array<string, mixed>  $xfields
	 *
	 * @return array<string, mixed>
	 */
	private static function metaFor(string $target, array $xfields): array {
		$name = str_starts_with($target, 'xfields.') ? substr($target, 8) : $target;
		$meta = $xfields[$name] ?? NULL;

		return is_array($meta) ? $meta : [];
	}

	/**
	 * @param   array<string, mixed>  $meta
	 */
	private static function joinSeparator(string $type, array $meta): string {
		// Ingest всегда режет URL по запятой — склейка image/file только через «,».
		if (in_array($type, ['image', 'file'], TRUE)) {
			return ',';
		}

		if (!empty($meta['dynamic'])) {
			$sep = (string) ($meta['separator'] ?? '');

			if ($sep !== '') {
				return $sep;
			}
		}

		if (!empty($meta['use_as_links'])) {
			$sep = (string) ($meta['links_separator'] ?? '');

			if ($sep !== '') {
				return $sep;
			}
		}

		if ($type === 'text' || $type === 'date') {
			$sep = (string) ($meta['select_separator'] ?? '');

			if ($sep !== '') {
				return $sep;
			}

			$sep = (string) ($meta['separator'] ?? '');

			if ($sep !== '') {
				return $sep;
			}
		}

		return ', ';
	}

	/**
	 * @param   array<string, mixed>  $meta
	 */
	private static function coercePiece(string $piece, string $type, array $meta): string {
		if ($type !== 'date') {
			return $piece;
		}

		$format = trim((string) ($meta['date_format'] ?? ''));

		if ($format === '') {
			$format = 'Y-m-d';
		}

		$formatted = FieldMapper::twigFormatDate($piece, $format);

		return $formatted !== '' ? $formatted : $piece;
	}

	private static function stringify(mixed $value): string {
		if (is_array($value)) {
			return FieldMapper::flattenPrintedList($value);
		}

		if (is_scalar($value) || $value instanceof \Stringable) {
			return trim((string) $value);
		}

		return '';
	}

}
