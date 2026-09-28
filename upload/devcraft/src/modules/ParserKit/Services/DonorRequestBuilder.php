<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Services\NewsFormFieldCatalog;

/**
 * Сборка HTTP-запроса к донору: адрес, метод, заголовки, тело, User-Agent.
 */
final class DonorRequestBuilder {

	private const string SEARCH_PLACEHOLDER = '{search}';

	public function __construct(
		private readonly DonorUrlBuilder $urlBuilder = new DonorUrlBuilder(),
		private readonly DonorUserAgent $userAgentResolver = new DonorUserAgent(),
	) {}

	/**
	 * @param   list<array{name?:string,value?:string,mode?:string,source?:string}>|null  $requestParams
	 *
	 * @return array{
	 *     url:string,
	 *     method:string,
	 *     headers:list<string>,
	 *     body:?string,
	 *     user_agent:string
	 * }
	 */
	public function build(
		Donor $donor,
		string $searchPhrase = '',
		?string $urlOverride = NULL,
		?array $requestParams = NULL,
	): array {
		$params = $requestParams ?? NewsFormFieldCatalog::paramsForRequest($donor->getRequestParams(), [], false);
		$url = $urlOverride ?? $this->urlBuilder->buildUrl($donor->url, $params, $searchPhrase);
		$method = strtoupper(trim($donor->http_method));

		if(!in_array($method, ['GET', 'POST'], true)) {
			$method = 'GET';
		}

		$headers = $this->headerLines($donor->getRequestHeaders(), $searchPhrase);
		$body = $this->substituteSearch($donor->request_body, $searchPhrase);
		$body = $body !== NULL && trim($body) === ''? NULL : $body;

		if($method === 'GET') {
			$body = NULL;
		}

		$config = DataManager::getConfig(ParserKitIdentity::code());
		$config = is_array($config)? $config : [];

		return [
			'url'         => $url,
			'method'      => $method,
			'headers'     => $headers,
			'body'        => $body,
			'user_agent'  => $this->userAgentResolver->resolve($donor, $config),
		];
	}

	/**
	 * Нужна ли непустая поисковая фраза для подстановки {search}.
	 *
	 * @param   list<array{name?:string,value?:string}>|null  $requestParams
	 */
	public function needsSearchPhrase(Donor $donor, ?array $requestParams = NULL): bool {
		$params = $requestParams ?? $donor->getRequestParams();

		if($this->urlBuilder->needsSearchPhrase($params, $donor->url)) {
			return true;
		}

		foreach($donor->getRequestHeaders() as $row) {
			if(str_contains((string) ($row['value'] ?? ''), self::SEARCH_PLACEHOLDER)) {
				return true;
			}
		}

		$body = $donor->request_body ?? '';

		return str_contains($body, self::SEARCH_PLACEHOLDER);
	}

	/**
	 * @param   list<array{name:string,value:string}>  $headers
	 *
	 * @return list<string>
	 */
	private function headerLines(array $headers, string $searchPhrase): array {
		$out = [];

		foreach($headers as $row) {
			$name = trim((string) ($row['name'] ?? ''));

			if($name === '') {
				continue;
			}

			$value = $this->substituteSearch((string) ($row['value'] ?? ''), $searchPhrase) ?? '';
			$name = str_replace(["\r", "\n"], '', $name);
			$value = str_replace(["\r", "\n"], '', $value);
			$out[] = $name . ': ' . $value;
		}

		return $out;
	}

	private function substituteSearch(?string $text, string $searchPhrase): ?string {
		if($text === NULL || $text === '') {
			return $text;
		}

		return str_replace(self::SEARCH_PLACEHOLDER, $searchPhrase, $text);
	}

}
