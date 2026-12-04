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
	 * @return array{url:string,method:string,headers:list<string>,body:?string,user_agent:string}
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

		$params = NewsFormFieldCatalog::paramsForRequest($schema->requestParams(), $formFields, $formFields !== []);
		// {search} кодируется в buildUrl; ранняя подстановка ломает кириллицу в FILTER_VALIDATE_URL.
		$endpoint = str_replace(self::KEY_PLACEHOLDER, self::SEARCH_PLACEHOLDER, $schema->endpoint ?? '');
		$base     = $this->urlBuilder->joinBase($donor->url, $endpoint);
		$url      = $this->urlBuilder->buildUrl($base, $params, $searchPhrase);
		$headers  = $this->headerLines($schema->requestHeaders(), self::SEARCH_PLACEHOLDER, $searchPhrase);
		$body     = $method === 'GET' ? NULL : $this->bodyString($schema->bodyRows(), $searchPhrase, $formFields, $authMethod);
		$config   = DataManager::getConfig(ParserKitIdentity::code());
		$config   = is_array($config) ? $config : [];

		return [
			'url'        => $url,
			'method'     => $method,
			'headers'    => $headers,
			'body'       => $body,
			'user_agent' => $this->userAgentResolver->resolve($donor, $config),
		];
	}

	/**
	 * Нужна ли непустая поисковая фраза для подстановки {search}.
	 *
	 * @param   list<array{name?:string,value?:string}>|null  $requestParams
	 */
	public function needsSearchPhrase(Donor $donor, ?array $requestParams = NULL): bool {
		$query  = $donor->schemaByPrefix(RequestSchema::PREFIX_QUERY);
		$params = $requestParams ?? ($query?->requestParams() ?? []);
		$base   = $donor->url . ($query?->endpoint ?? '');

		if ($this->urlBuilder->needsSearchPhrase($params, $base)) {
			return TRUE;
		}

		foreach ($query?->requestHeaders() ?? [] as $row) {
			if (str_contains((string) ($row['value'] ?? ''), self::SEARCH_PLACEHOLDER)) {
				return TRUE;
			}
		}

		foreach ($query?->bodyRows() ?? [] as $row) {
			if (str_contains((string) ($row['value'] ?? ''), self::SEARCH_PLACEHOLDER)) {
				return TRUE;
			}
		}

		return FALSE;
	}

	/**
	 * @param   list<array{name:string,value:string}>  $headers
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
	 * Строки тела становятся одним объектом JSON.
	 * Одно поле типа `json` уходит корнем (без обёртки по имени) — иначе JSON-RPC видит `{"body":{…}}` и отвечает Invalid Request.
	 * Битый вложенный JSON не отправляется.
	 *
	 * @param   list<array{name?:string,type?:string,value?:string,source?:string}>  $rows
	 * @param   array<string, mixed>                                                 $formFields
	 * @param   array<string, mixed>|null                                            $authMethod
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
	 * @param   array<string, mixed>  $row
	 * @param   array<string, mixed>  $formFields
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
	 * @return array<mixed>|scalar|null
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

	private function substitute(?string $text, string $token, string $replacement): ?string {
		if ($text === NULL || $text === '') {
			return $text;
		}

		return str_replace($token, $replacement, $text);
	}

}
