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
	 * Проверяет, нужен ли поисковый параметр в URL или теле запроса.
	 *
	 * @param   array   $params   Параметры запроса.
	 * @param   string  $baseUrl  Строковое значение.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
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
	 * Собирает URL схемы с плейсхолдерами.
	 *
	 * @param   string  $baseUrl
	 * @param   array   $params
	 * @param   string  $search  Поисковая фраза.
	 *
	 * @return string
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

	/**
	 * Склеивает базовый URL донора с относительным путём схемы.
	 *
	 * @param   string  $base      Базовый URL.
	 * @param   string  $endpoint  Строковое значение.
	 *
	 * @return string Строковый результат.
	 */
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
	 * Нужен ли ключ записи для схемы.
	 *
	 * @param   string  $recordUrl
	 *
	 * @return bool
	 */
	public function needsRecordKey(string $recordUrl): bool {
		return str_contains($recordUrl, self::SEARCH_PLACEHOLDER) || str_contains($recordUrl, self::KEY_PLACEHOLDER);
	}

	/**
	 * URL карточки записи по ключу.
	 *
	 * @param   string  $recordUrl
	 * @param   string  $key  Ключ кэша.
	 *
	 * @return string
	 */
	public function buildRecordUrl(string $recordUrl, string $key): string {
		return str_replace(self::KEY_PLACEHOLDER, rawurlencode($key), $recordUrl);
	}

}
