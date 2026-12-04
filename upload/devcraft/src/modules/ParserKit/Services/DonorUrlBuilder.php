<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

/**
 * Сборка адреса донора из базового URL и параметров запроса.
 */
final class DonorUrlBuilder {

	private const string SEARCH_PLACEHOLDER = '{search}';

	private const string KEY_PLACEHOLDER = '{key}';

	/**
	 * @param   list<array{name?:string,value?:string}>|list<array<string, string>>  $params
	 */
	public function needsSearchPhrase(array $params, string $baseUrl = ''): bool {
		if($baseUrl !== '' && str_contains($baseUrl, self::SEARCH_PLACEHOLDER)) {
			return true;
		}

		foreach($params as $param) {
			if(!is_array($param)) {
				continue;
			}

			if(str_contains((string) ($param['value'] ?? ''), self::SEARCH_PLACEHOLDER)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param   list<array{name?:string,value?:string}>|list<array<string, string>>  $params
	 */
	public function buildUrl(string $baseUrl, array $params, string $search): string {
		$baseUrl = str_replace(self::SEARCH_PLACEHOLDER, rawurlencode($search), $baseUrl);
		$query = [];

		foreach($params as $param) {
			if(!is_array($param)) {
				continue;
			}

			$name = trim((string) ($param['name'] ?? ''));

			if($name === '') {
				continue;
			}

			$value = str_replace(self::SEARCH_PLACEHOLDER, $search, (string) ($param['value'] ?? ''));
			$query[$name] = $value;
		}

		if($query === []) {
			return $baseUrl;
		}

		$separator = str_contains($baseUrl, '?')? '&' : '?';

		return $baseUrl . $separator . http_build_query($query);
	}

	/** Пустой путь оставляет основной адрес. Абсолютный путь берётся как есть. */
	public function joinBase(string $base, string $endpoint): string {
		$endpoint = trim($endpoint);

		if($endpoint === '') {
			return $base;
		}

		if(preg_match('#^[a-z][a-z0-9+.-]*://#i', $endpoint)) {
			return $endpoint;
		}

		return rtrim($base, '/') . '/' . ltrim($endpoint, '/');
	}

	/**
	 * Публичный метод `needsRecordKey`.
	 */
	public function needsRecordKey(string $recordUrl): bool {
		return str_contains($recordUrl, self::SEARCH_PLACEHOLDER) || str_contains($recordUrl, self::KEY_PLACEHOLDER);
	}

	/**
	 * Публичный метод `buildRecordUrl`.
	 */
	public function buildRecordUrl(string $recordUrl, string $key): string {
		return str_replace(self::KEY_PLACEHOLDER, rawurlencode($key), $recordUrl);
	}

}
