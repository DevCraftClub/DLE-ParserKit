<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\RequestSchema;
use RuntimeException;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Services\NewsFormFieldCatalog;

/**
 * Сборка HTTP-запроса к донору: адрес, метод, заголовки, тело, User-Agent.
 */
final class DonorRequestBuilder {

	private const string SEARCH_PLACEHOLDER = '{search}';

	private const string KEY_PLACEHOLDER    = '{key}';

	/**
	 * Создаёт экземпляр.
	 */
	public function __construct(
		private readonly DonorUrlBuilder $urlBuilder = new DonorUrlBuilder(),
		private readonly DonorUserAgent  $userAgentResolver = new DonorUserAgent(),
	) {}

	/**
	 * Адрес, метод, заголовки и тело одной схемы запроса.
	 *
	 * @param   array<string, mixed>       $formFields
	 * @param   array<string, mixed>|null  $authMethod
	 *
	 * @return array{
	 *     url:string,
	 *     method:string,
	 *     headers:list<string>,
	 *     body:?string,
	 *     user_agent:string,
	 *     proxy:array{mode:string,fixed_id:?int}
	 * }
	 */
	public function buildForSchema(
		Donor         $donor,
		RequestSchema $schema,
		string        $searchPhrase = '',
		array         $formFields = [],
		?array        $authMethod = NULL,
	): array {
		$method = strtoupper(trim($schema->http_method));

		if (!in_array($method, ['GET', 'POST'], TRUE)) {
			$method = 'GET';
		}

		$context = new DonorRequestContext();
		$resolved = $context->resolveForSchema(
			$schema->context_mode !== '' ? $schema->context_mode : DonorRequestContext::MODE_OWN,
			$donor->requestContext(),
			$schema->requestHeaders(),
			$schema->requestParams(),
			$schema->bodyRows(),
		);

		$params = NewsFormFieldCatalog::paramsForRequest($resolved['params'], $formFields, $formFields !== []);
		// {search} кодируется в buildUrl; ранняя подстановка ломает кириллицу в FILTER_VALIDATE_URL.
		$endpoint = str_replace(self::KEY_PLACEHOLDER, self::SEARCH_PLACEHOLDER, $schema->endpoint ?? '');
		$base     = $this->urlBuilder->joinBase($donor->url, $endpoint);
		$url      = $this->urlBuilder->buildUrl($base, $params, $searchPhrase);
		$headers  = $this->headerLines($resolved['headers'], self::SEARCH_PLACEHOLDER, $searchPhrase);
		$cookie   = $context->cookieHeaderValue($resolved['cookies']);

		if ($cookie !== '') {
			$headers = $this->withHeaderLine($headers, 'Cookie', $cookie);
		}

		$body   = $method === 'GET' ? NULL : $this->bodyString($resolved['body'], $searchPhrase, $formFields, $authMethod);
		$config = DataManager::getConfig(ParserKitIdentity::code());
		$config = is_array($config) ? $config : [];

		return [
			'url'        => $url,
			'method'     => $method,
			'headers'    => $headers,
			'body'       => $body,
			'user_agent' => $this->userAgentResolver->resolve($donor, $config),
			'proxy'      => $resolved['proxy'],
		];
	}

	/**
	 * Нужна ли непустая поисковая фраза для подстановки {search}.
	 *
	 * @param   Donor   $donor          Параметр метода.
	 * @param   ?array  $requestParams  Массив параметров.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	public function needsSearchPhrase(Donor $donor, ?array $requestParams = NULL): bool {
		$query = $donor->schemaByPrefix(RequestSchema::PREFIX_QUERY);

		if ($query === NULL) {
			return FALSE;
		}

		$context  = new DonorRequestContext();
		$resolved = $context->resolveForSchema(
			$query->context_mode !== '' ? $query->context_mode : DonorRequestContext::MODE_OWN,
			$donor->requestContext(),
			$query->requestHeaders(),
			$requestParams ?? $query->requestParams(),
			$query->bodyRows(),
		);
		$params = $resolved['params'];
		$base   = $donor->url . ($query->endpoint ?? '');

		if ($this->urlBuilder->needsSearchPhrase($params, $base)) {
			return TRUE;
		}

		foreach ($resolved['headers'] as $row) {
			if (str_contains((string) ($row['value'] ?? ''), self::SEARCH_PLACEHOLDER)) {
				return TRUE;
			}
		}

		foreach ($resolved['body'] as $row) {
			if (str_contains((string) ($row['value'] ?? ''), self::SEARCH_PLACEHOLDER)) {
				return TRUE;
			}
		}

		return FALSE;
	}

	/**
	 * Строки HTTP-заголовков из схемы.
	 *
	 * @param   array   $headers  HTTP-заголовки.
	 * @param   string  $token  Секрет или Bearer-токен.
	 * @param   string  $replacement  Подставляемый текст.
	 *
	 * @return list<string>
	 */
	private function headerLines(array $headers, string $token, string $replacement): array {
		$out = [];

		foreach ($headers as $row) {
			$name = trim((string) ($row['name'] ?? ''));

			if ($name === '') {
				continue;
			}

			$value = $this->substitute((string) ($row['value'] ?? ''), $token, $replacement) ?? '';
			$name  = str_replace(["\r", "\n"], '', $name);
			$value = str_replace(["\r", "\n"], '', $value);
			$out[] = $name . ': ' . $value;
		}

		return $out;
	}

	/**
	 * Добавляет или заменяет заголовок по имени (без учёта регистра).
	 *
	 * @param   list<string>  $headers
	 *
	 * @return list<string>
	 */
	private function withHeaderLine(array $headers, string $name, string $value): array {
		$name  = str_replace(["\r", "\n"], '', $name);
		$value = str_replace(["\r", "\n"], '', $value);
		$needle = strtolower($name);
		$out    = [];
		$done   = FALSE;

		foreach ($headers as $line) {
			$pos = strpos($line, ':');

			if ($pos !== FALSE && strtolower(trim(substr($line, 0, $pos))) === $needle) {
				if (!$done) {
					$out[] = $name . ': ' . $value;
					$done  = TRUE;
				}
				continue;
			}

			$out[] = $line;
		}

		if (!$done) {
			$out[] = $name . ': ' . $value;
		}

		return $out;
	}

	/**
	 * Строки тела становятся одним объектом JSON.
	 *
	 * @param   array   $rows          Массив параметров.
	 * @param   string  $searchPhrase  Строковое значение.
	 * @param   array   $formFields    Массив параметров.
	 * @param   ?array  $authMethod    Массив параметров.
	 *
	 * @return ?string Значение типа string или null.
	 */
	public function bodyString(array $rows, string $searchPhrase, array $formFields = [], ?array $authMethod = NULL): ?string {
		$object       = [];
		$soloJsonKey  = NULL;
		$jsonRowCount = 0;

		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));

			if ($name === '') {
				continue;
			}

			$object[$name] = $this->bodyValue($row, $searchPhrase, $formFields);

			if ((string) ($row['type'] ?? '') === 'json') {
				$jsonRowCount++;
				$soloJsonKey = $name;
			}
		}

		$overlay = $authMethod === NULL ? NULL : (new DonorRequestAuth())->bodyField($authMethod);

		if ($object === []) {
			return NULL;
		}

		// Одно JSON-поле → корень тела (JSON-RPC и т.п.); auth вливаем в объект, не оборачиваем.
		if ($jsonRowCount === 1 && $soloJsonKey !== NULL && count($object) === 1 && array_key_exists($soloJsonKey, $object)) {
			$root = $object[$soloJsonKey];

			if (is_array($root) && $overlay !== NULL) {
				$root[$overlay['name']] = $overlay['value'];
			}

			if (is_array($root) || $overlay === NULL) {
				return (string) json_encode($root, JSON_UNESCAPED_UNICODE);
			}

			// Скалярный JSON + auth: запасная обёртка по имени поля и auth.
			return (string) json_encode([
				$soloJsonKey     => $root,
				$overlay['name'] => $overlay['value'],
			], JSON_UNESCAPED_UNICODE);
		}

		if ($overlay !== NULL) {
			$object[$overlay['name']] = $overlay['value'];
		}

		return (string) json_encode($object, JSON_UNESCAPED_UNICODE);
	}

	/**
	 * Значение поля тела для способа входа.
	 *
	 * @param   array   $row  Строка данных.
	 * @param   string  $searchPhrase
	 * @param   array   $formFields  Поля формы новости.
	 *
	 * @return mixed
	 */
	private function bodyValue(array $row, string $searchPhrase, array $formFields): mixed {
		$type  = (string) ($row['type'] ?? 'string');
		$value = (string) ($row['value'] ?? '');

		if ($type === 'news') {
			$value = NewsFormFieldCatalog::paramsForRequest([
				[
					'name'   => 'v',
					'mode'   => 'dynamic',
					'source' => (string) ($row['source'] ?? ''),
				],
			], $formFields, TRUE)[0]['value'] ?? '';
		}

		if ($type === 'json') {
			return $this->bodyJsonValue($value, $searchPhrase);
		}

		$value = str_replace(self::SEARCH_PLACEHOLDER, $searchPhrase, $value);

		if ($type === 'number') {
			return is_numeric($value) ? $value + 0 : 0;
		}

		if ($type === 'bool') {
			return in_array(strtolower($value), ['1', 'true', 'yes', 'да'], TRUE);
		}

		return $value;
	}

	/**
	 * Подставляет {search} в JSON-строку тела без поломки кавычек и «голого» токена.
	 *
	 * @param   string  $template      Текст шаблона Twig.
	 * @param   string  $searchPhrase  Строковое значение.
	 *
	 * @return mixed Значение типа mixed.
	 */
	private function bodyJsonValue(string $template, string $searchPhrase): mixed {
		if ($template === '') {
			return NULL;
		}

		$sentinel = '__PK_SEARCH__';
		$prepared = str_replace(self::SEARCH_PLACEHOLDER, $sentinel, $template);
		// Голый токен (showId: {search}) — в кавычки, чтобы JSON разобрался; значение вернём ниже.
		$prepared = (string) preg_replace(
			'/(?<!["\\w])' . preg_quote($sentinel, '/') . '(?!["\\w])/',
			'"' . $sentinel . '"',
			$prepared,
		);
		$decoded  = json_decode($prepared, TRUE);

		if (json_last_error() !== JSON_ERROR_NONE) {
			throw new RuntimeException(__('Вложенный JSON в теле не разбирается и не отправлен'));
		}

		return $this->replaceSearchSentinel($decoded, $sentinel, $searchPhrase);
	}

	/**
	 * Замена маркера в том же массиве (без сборки второго дерева `$out`).
	 *
	 * @param   mixed  $node
	 *
	 * @return mixed
	 */
	private function replaceSearchSentinel(mixed $node, string $sentinel, string $searchPhrase): mixed {
		if (is_array($node)) {
			foreach ($node as $key => $child) {
				$node[$key] = $this->replaceSearchSentinel($child, $sentinel, $searchPhrase);
			}

			return $node;
		}

		if (!is_string($node)) {
			return $node;
		}

		if ($node === $sentinel) {
			return is_numeric($searchPhrase) && !str_contains($searchPhrase, 'e') && !str_contains($searchPhrase, 'E')
				? $searchPhrase + 0
				: $searchPhrase;
		}

		if (!str_contains($node, $sentinel)) {
			return $node;
		}

		return str_replace($sentinel, $searchPhrase, $node);
	}

	/**
	 * Подставляет плейсхолдеры в шаблонную строку.
	 *
	 * @param   ?string  $text         Текстовая строка.
	 * @param   string   $token        Строковое значение.
	 * @param   string   $replacement  Строковое значение.
	 *
	 * @return ?string Значение типа string или null.
	 */
	private function substitute(?string $text, string $token, string $replacement): ?string {
		if ($text === NULL || $text === '') {
			return $text;
		}

		return str_replace($token, $replacement, $text);
	}

}
