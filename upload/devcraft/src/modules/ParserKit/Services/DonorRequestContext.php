<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

/**
 * Общий HTTP-контекст донора (shell): header/query/body/cookie-like/proxy.
 */
final class DonorRequestContext {

	public const string MODE_INHERIT = 'inherit';

	public const string MODE_OWN     = 'own';

	public const string MODE_MERGE   = 'merge';

	/** @var list<string> */
	public const array MODES = [self::MODE_INHERIT, self::MODE_OWN, self::MODE_MERGE];

	/** @var list<string> */
	public const array PROXY_TYPES = ['http', 'https', 'socks4', 'socks5', 'socks4a'];

	/**
	 * Пустой нормализованный контекст.
	 *
	 * @return array{
	 *     headers:list<array<string,string>>,
	 *     params:list<array<string,string>>,
	 *     body:list<array<string,string>>,
	 *     cookies:list<array{name:string,value:string}>,
	 *     proxy:array{mode:string,fixed_id:?int}
	 * }
	 */
	public function empty(): array {
		return [
			'headers' => [],
			'params'  => [],
			'body'    => [],
			'cookies' => [],
			'proxy'   => [
				'mode'     => 'off',
				'fixed_id' => NULL,
			],
		];
	}

	/**
	 * Нормализует произвольный массив в структуру контекста.
	 *
	 * @param   mixed  $raw  Сырые данные формы/файла/JSON.
	 *
	 * @return array{
	 *     headers:list<array<string,string>>,
	 *     params:list<array<string,string>>,
	 *     body:list<array<string,string>>,
	 *     cookies:list<array{name:string,value:string}>,
	 *     proxy:array{mode:string,fixed_id:?int}
	 * }
	 */
	public function normalize(mixed $raw): array {
		$base = $this->empty();

		if (!is_array($raw)) {
			return $base;
		}

		$base['headers'] = $this->normalizeNamedRows($raw['headers'] ?? []);
		$base['params']  = $this->normalizeNamedRows($raw['params'] ?? []);
		$base['body']    = $this->normalizeBodyRows($raw['body'] ?? []);
		$base['cookies'] = $this->normalizeCookies($raw['cookies'] ?? []);
		$base['proxy']   = $this->normalizeProxy($raw['proxy'] ?? []);

		return $base;
	}

	/**
	 * Режим наследования схемы (legacy без поля = own).
	 */
	public function normalizeMode(mixed $raw): string {
		$mode = trim((string) $raw);

		return in_array($mode, self::MODES, TRUE) ? $mode : self::MODE_OWN;
	}

	/**
	 * Собирает эффективные группы HTTP по режиму схемы.
	 *
	 * @param   array{
	 *     headers?:list<array<string,string>>,
	 *     params?:list<array<string,string>>,
	 *     body?:list<array<string,string>>,
	 *     cookies?:list<array{name:string,value:string}>,
	 *     proxy?:array{mode:string,fixed_id:?int}
	 * }  $common
	 * @param   list<array<string,mixed>>  $schemaHeaders
	 * @param   list<array<string,mixed>>  $schemaParams
	 * @param   list<array<string,mixed>>  $schemaBody
	 *
	 * @return array{
	 *     headers:list<array<string,mixed>>,
	 *     params:list<array<string,mixed>>,
	 *     body:list<array<string,mixed>>,
	 *     cookies:list<array{name:string,value:string}>,
	 *     proxy:array{mode:string,fixed_id:?int}
	 * }
	 */
	public function resolveForSchema(
		string $mode,
		array  $common,
		array  $schemaHeaders,
		array  $schemaParams,
		array  $schemaBody,
	): array {
		$mode    = $this->normalizeMode($mode);
		$common  = $this->normalize($common);
		$empty   = $this->empty();

		if ($mode === self::MODE_OWN) {
			return [
				'headers' => $schemaHeaders,
				'params'  => $schemaParams,
				'body'    => $schemaBody,
				'cookies' => [],
				'proxy'   => $empty['proxy'],
			];
		}

		$commonParams = $this->paramsAsSchemaRows($common['params']);

		if ($mode === self::MODE_INHERIT) {
			return [
				'headers' => $common['headers'],
				'params'  => $commonParams,
				'body'    => $common['body'],
				'cookies' => $common['cookies'],
				'proxy'   => $common['proxy'],
			];
		}

		return [
			'headers' => $this->mergeNamedRows($common['headers'], $schemaHeaders),
			'params'  => $this->mergeNamedRows($commonParams, $schemaParams),
			'body'    => $this->mergeNamedRows($common['body'], $schemaBody),
			'cookies' => $common['cookies'],
			'proxy'   => $common['proxy'],
		];
	}

	/**
	 * Cookie-пары → значение заголовка Cookie.
	 *
	 * @param   list<array{name?:string,value?:string}>  $cookies
	 */
	public function cookieHeaderValue(array $cookies): string {
		$parts = [];

		foreach ($cookies as $row) {
			if (!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));

			if ($name === '') {
				continue;
			}

			$parts[] = $name . '=' . (string) ($row['value'] ?? '');
		}

		return implode('; ', $parts);
	}

	/**
	 * @param   list<array<string,string>>  $rows
	 *
	 * @return list<array<string,mixed>>
	 */
	private function paramsAsSchemaRows(array $rows): array {
		$out = [];

		foreach ($rows as $row) {
			$name = trim((string) ($row['name'] ?? ''));

			if ($name === '') {
				continue;
			}

			$source = trim((string) ($row['source'] ?? ''));

			if ($source !== '') {
				$out[] = [
					'name'   => $name,
					'mode'   => 'dynamic',
					'value'  => '',
					'source' => $source,
				];
				continue;
			}

			$out[] = [
				'name'   => $name,
				'mode'   => 'predefined',
				'value'  => (string) ($row['value'] ?? ''),
				'source' => '',
			];
		}

		return $out;
	}

	/**
	 * База + оверлей по имени (без учёта регистра); оверлей побеждает.
	 *
	 * @param   list<array<string,mixed>>  $base
	 * @param   list<array<string,mixed>>  $overlay
	 *
	 * @return list<array<string,mixed>>
	 */
	private function mergeNamedRows(array $base, array $overlay): array {
		$byKey = [];
		$order = [];

		foreach ([$base, $overlay] as $batch) {
			foreach ($batch as $row) {
				if (!is_array($row)) {
					continue;
				}

				$name = trim((string) ($row['name'] ?? ''));

				if ($name === '') {
					continue;
				}

				$key = mb_strtolower($name);

				if (!isset($byKey[$key])) {
					$order[] = $key;
				}

				$byKey[$key] = $row;
			}
		}

		$out = [];

		foreach ($order as $key) {
			$out[] = $byKey[$key];
		}

		return $out;
	}

	/**
	 * @param   mixed  $rows
	 *
	 * @return list<array<string,string>>
	 */
	private function normalizeNamedRows(mixed $rows): array {
		if (!is_array($rows)) {
			return [];
		}

		$out = [];

		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));

			if ($name === '') {
				continue;
			}

			$out[] = [
				'name'   => $name,
				'value'  => (string) ($row['value'] ?? ''),
				'source' => (string) ($row['source'] ?? ''),
			];
		}

		return $out;
	}

	/**
	 * @param   mixed  $rows
	 *
	 * @return list<array<string,string>>
	 */
	private function normalizeBodyRows(mixed $rows): array {
		if (!is_array($rows)) {
			return [];
		}

		$out = [];

		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));
			$type = (string) ($row['type'] ?? 'string');

			if ($name === '' || !in_array($type, ['string', 'number', 'bool', 'news', 'json'], TRUE)) {
				continue;
			}

			$out[] = [
				'name'   => $name,
				'type'   => $type,
				'value'  => (string) ($row['value'] ?? ''),
				'source' => (string) ($row['source'] ?? ''),
			];
		}

		return $out;
	}

	/**
	 * @param   mixed  $rows
	 *
	 * @return list<array{name:string,value:string}>
	 */
	private function normalizeCookies(mixed $rows): array {
		if (!is_array($rows)) {
			return [];
		}

		$out = [];

		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));

			if ($name === '') {
				continue;
			}

			$out[] = [
				'name'  => $name,
				'value' => (string) ($row['value'] ?? ''),
			];
		}

		return $out;
	}

	/**
	 * @param   mixed  $raw
	 *
	 * @return array{mode:string,fixed_id:?int}
	 */
	private function normalizeProxy(mixed $raw): array {
		$mode = 'off';
		$id   = NULL;

		if (is_array($raw)) {
			$candidate = trim((string) ($raw['mode'] ?? 'off'));

			if (in_array($candidate, ['off', 'fixed', 'pool'], TRUE)) {
				$mode = $candidate;
			}

			if (array_key_exists('fixed_id', $raw) && $raw['fixed_id'] !== NULL && $raw['fixed_id'] !== '') {
				$id = (int) $raw['fixed_id'];
				$id = $id > 0 ? $id : NULL;
			}
		}

		return [
			'mode'     => $mode,
			'fixed_id' => $id,
		];
	}

}
