<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Support\DleDataService;

/**
 * Поля формы новости для фразы {search} и для значений параметров запроса.
 */
final class NewsFormFieldCatalog {

	/**
	 * @return list<array{value:string,label:string}>
	 */
	public static function searchOptions(): array {
		return self::withXfields(TRUE);
	}

	/**
	 * @return list<array{value:string,label:string}>
	 */
	public static function paramOptions(): array {
		return self::withXfields(FALSE);
	}

	/**
	 * Публичный метод `normalizeSearchSource`.
	 */
	public static function normalizeSearchSource(?string $source): string {
		$source = trim((string) $source);

		return self::isSearchSource($source) ? $source : 'title';
	}

	/**
	 * Публичный метод `isSearchSource`.
	 */
	public static function isSearchSource(string $source): bool {
		return self::hasValue(self::searchOptions(), $source);
	}

	/**
	 * Публичный метод `isParamSource`.
	 */
	public static function isParamSource(string $source): bool {
		return self::hasValue(self::paramOptions(), $source);
	}

	/**
	 * Публичный метод `label`.
	 */
	public static function label(string $source): string {
		foreach (self::paramOptions() as $row) {
			if ($row['value'] === $source) {
				return $row['label'];
			}
		}

		return $source === 'title' ? 'Заголовок' : $source;
	}

	/**
	 * @param   array<string, mixed>  $row
	 *
	 * @return array{name:string,value:string,mode:string,source:string}|null
	 */
	public static function normalizeParam(array $row): ?array {
		$name = trim((string) ($row['name'] ?? ''));

		if ($name === '') {
			return NULL;
		}

		$value   = (string) ($row['value'] ?? '');
		$source  = trim((string) ($row['source'] ?? ''));
		$dynamic = ($row['mode'] ?? '') === 'dynamic';

		if ($dynamic && self::isParamSource($source)) {
			return [
				'name'   => $name,
				'value'  => '',
				'mode'   => 'dynamic',
				'source' => $source,
			];
		}

		return [
			'name'   => $name,
			'value'  => $value,
			'mode'   => 'predefined',
			'source' => '',
		];
	}

	/**
	 * @param   list<array<string, mixed>>  $params
	 * @param   array<string, mixed>        $fields
	 *
	 * @return list<array{name:string,value:string}>
	 */
	public static function paramsForRequest(array $params, array $fields, bool $fromNews): array {
		$out = [];

		foreach ($params as $row) {
			if (!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));

			if ($name === '') {
				continue;
			}

			$value = (string) ($row['value'] ?? '');

			if (($row['mode'] ?? '') === 'dynamic') {
				$value = $fromNews ? self::valueFromFields((string) ($row['source'] ?? ''), $fields) : '';
			}

			$out[] = [
				'name'  => $name,
				'value' => $value,
			];
		}

		return $out;
	}

	/**
	 * @param   array<string, mixed>  $fields
	 */
	public static function valueFromFields(string $source, array $fields): string {
		if (!self::isParamSource($source)) {
			return '';
		}

		$raw = trim((string) ($fields[$source] ?? ''));

		if ($source !== 'short_story' && $source !== 'full_story') {
			return $raw;
		}

		$text = trim(html_entity_decode(strip_tags($raw), ENT_QUOTES|ENT_HTML5, 'UTF-8'));
		$text = preg_replace('/\s+/u', ' ', $text);

		return trim((string) $text);
	}

	/**
	 * @return list<array{value:string,label:string}>
	 */
	private static function builtin(): array {
		return [
			['value' => 'title', 'label' => 'Заголовок'],
			['value' => 'alt_name', 'label' => 'ЧПУ'],
			['value' => 'tags', 'label' => 'Теги'],
			['value' => 'descr', 'label' => 'Описание'],
			['value' => 'keywords', 'label' => 'Ключевые слова'],
			['value' => 'short_story', 'label' => 'Краткое описание'],
			['value' => 'full_story', 'label' => 'Полный текст'],
		];
	}

	/**
	 * @return list<array{value:string,label:string}>
	 */
	private static function withXfields(bool $textOnly): array {
		$fields = self::builtin();

		try {
			$xfields = DleDataService::postXfields();
		} catch (\Throwable) {
			$xfields = [];
		}

		foreach ($xfields as $name => $meta) {
			$name = (string) $name;

			if ($name === '') {
				continue;
			}

			$type = is_array($meta) ? (string) ($meta['type'] ?? '') : '';

			if ($textOnly && $type !== 'text') {
				continue;
			}

			$label = is_array($meta) ? trim((string) ($meta['description'] ?? $meta['title'] ?? '')) : '';

			if ($label === '') {
				$label = $name;
			}

			$fields[] = [
				'value' => 'xfields.' . $name,
				'label' => $label . ' (' . $name . ')',
			];
		}

		return $fields;
	}

	/**
	 * @param   list<array{value:string,label:string}>  $options
	 */
	private static function hasValue(array $options, string $source): bool {
		foreach ($options as $row) {
			if ($row['value'] === $source) {
				return TRUE;
			}
		}

		return FALSE;
	}

}
