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
