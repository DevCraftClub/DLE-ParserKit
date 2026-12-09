<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\Donor\DonorDriverRegistry;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\RequestSchema;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Services\Dto\ProbeResult;

/**
 * Опрос схем запроса донора.
 */
final class DonorProbeCoordinator {

	/**
	 * Создаёт экземпляр.
	 */
	public function __construct(
		private readonly ProbeService $probeService = new ProbeService(),
	) {}

	/**
	 * Опции опроса из настроек модуля.
	 *
	 * @return array
	 */
	public function moduleOptions(): array {
		$config = DataManager::getConfig(ParserKitIdentity::code());
		$config = is_array($config)? $config : [];

		return [
			'timeout_sec' => self::clamp((int) ($config['probe_timeout_sec'] ?? 30), 1, 60),
			'max_bytes'   => self::clamp((int) ($config['probe_max_bytes'] ?? 2_097_152), 1024, 16_777_216),
			'max_items'   => self::clamp((int) ($config['probe_max_items'] ?? 100), 1, 500),
			'user_agent'  => trim((string) ($config['http_user_agent'] ?? 'DLE-ParserKit/210.1.1')),
		];
	}

	/**
	 * Ограничивает число диапазоном min…max.
	 *
	 * @param   int  $value  Значение для преобразования.
	 * @param   int  $min    Нижняя граница.
	 * @param   int  $max    Верхняя граница.
	 *
	 * @return int Целое число.
	 */
	private static function clamp(int $value, int $min, int $max): int {
		return max($min, min($max, $value));
	}

	/**
	 * Ключ краткого кэша ответа донора.
	 *
	 * @param   Donor          $donor  Донор.
	 * @param   RequestSchema  $schema  Схема запроса.
	 * @param   string         $phrase  Поисковая фраза.
	 * @param   array          $formFields  Поля формы новости.
	 *
	 * @return string
	 */
	/**
	 * @param   array<string, mixed>  $formFields
	 * @param   array<string, mixed>  $extraOptions
	 */
	private function fetchCacheKey(
		Donor         $donor,
		RequestSchema $schema,
		string        $phrase,
		array         $formFields,
		array         $extraOptions = [],
	): string {
		$payload = [
			'd' => $donor->id(),
			's' => $schema->id(),
			'p' => $phrase,
			'f' => $formFields,
			'c' => (string) ($extraOptions['captcha_token'] ?? ''),
		];

		return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE));
	}

	/**
	 * Опрос одной схемы запроса кругом способов входа.
	 * 401, 403 и ошибка выдачи ключа пишутся на способ. Лишний запрос без входа не уходит.
	 *
	 * @param   array<string, mixed>  $formFields
	 * @param   array<string, mixed>  $extraOptions  Например captcha_token.
	 *
	 * @return array{probe:ProbeResult,request:array{url:string,method:string,headers:list<string>,body:mixed}}
	 */
	public function fetchSchema(
		Donor         $donor,
		RequestSchema $schema,
		string        $phrase,
		array         $formFields = [],
		array         $extraOptions = [],
	): array {
		$cacheKey = $this->fetchCacheKey($donor, $schema, $phrase, $formFields, $extraOptions);
		$cached   = DonorFetchCache::get($cacheKey);

		if ($cached !== NULL) {
			$probeData = $cached['probe'] ?? [];
			$request   = $cached['request'] ?? ['url' => '', 'method' => 'GET', 'headers' => [], 'body' => NULL];

			return [
				'probe'   => new ProbeResult(
					status: (string) ($probeData['status'] ?? 'error'),
					format: (string) ($probeData['format'] ?? 'unknown'),
					body: (string) ($probeData['body'] ?? ''),
					error: isset($probeData['error']) ? (string) $probeData['error'] : NULL,
					elapsed_ms: (int) ($probeData['elapsed_ms'] ?? 0),
					http_code: (int) ($probeData['http_code'] ?? 0),
					decoded: is_array($probeData['decoded'] ?? NULL) ? $probeData['decoded'] : NULL,
				),
				'request' => [
					'url'     => (string) ($request['url'] ?? ''),
					'method'  => (string) ($request['method'] ?? 'GET'),
					'headers' => array_values(array_map('strval', $request['headers'] ?? [])),
					'body'    => $request['body'] ?? NULL,
				],
			];
		}

		$host = (string) (parse_url($donor->url, PHP_URL_HOST) ?? '');

		if (!DonorFetchCache::allowHost($host)) {
			return [
				'probe'   => new ProbeResult(
					status: 'error',
					error: __('Слишком много запросов к этому донору за минуту. Подождите и повторите.'),
				),
				'request' => [
					'url'     => $donor->url,
					'method'  => 'GET',
					'headers' => [],
					'body'    => NULL,
				],
			];
		}

		$auth    = new DonorRequestAuth();
		$builder = new DonorRequestBuilder();
		$pool    = $donor->authPool();
		$order   = $auth->attemptOrder($pool);
		$methods = $pool['methods'];
		$base    = $this->moduleOptions();
		$driver  = DonorDriverRegistry::get($donor->parse_type);
		$last    = new ProbeResult(status: 'error', error: __('Запрос не выполнен'));
		$lastReq = [
			'url'     => '',
			'method'  => 'GET',
			'headers' => [],
			'body'    => NULL,
		];
		$tries   = $order !== []? $order : [['index' => -1, 'method' => ['type' => 'none']]];

		foreach($tries as $try) {
			$index  = $try['index'];
			$method = $try['method'];
			$built  = $builder->buildForSchema($donor, $schema, $phrase, $formFields, $method);
			$options = $base;
			$options['user_agent']   = $built['user_agent'];
			$options['http_method']  = $built['method'];
			$options['http_headers'] = $built['headers'];
			$options['request_body'] = $built['body'];
			$options['proxy']        = $built['proxy'] ?? ['mode' => 'off', 'fixed_id' => NULL];

			if (!empty($extraOptions['captcha_token'])) {
				$options['captcha_token'] = (string) $extraOptions['captcha_token'];
			}

			try {
				$applied = $auth->apply($method, $built['url'], $options);
				$req = [
					'url'     => (string) $applied['url'],
					'method'  => (string) ($applied['options']['http_method'] ?? $built['method']),
					'headers' => array_values(array_map('strval', $applied['options']['http_headers'] ?? [])),
					'body'    => $applied['options']['request_body'] ?? NULL,
				];
				$lastReq = $req;
				$probe   = $driver->probe($applied['url'], $applied['options']);
			} catch(\Throwable $e) {
				$safe = $this->probeService->publicError($e);

				if($index >= 0) {
					$methods[$index]['last_error'] = $safe;
				}

				$last = new ProbeResult(status: 'error', error: $safe);

				continue;
			}

			if($probe->isSuccess()) {
				if($index >= 0) {
					$methods[$index]['last_error'] = '';
				}

				$donor->replaceAuthPool(['random' => $pool['random'], 'methods' => $methods]);

				DonorFetchCache::put($cacheKey, [
					'probe'   => [
						'status'     => $probe->status,
						'format'     => $probe->format,
						'body'       => $probe->body,
						'error'      => $probe->error,
						'elapsed_ms' => $probe->elapsed_ms,
						'http_code'  => $probe->http_code,
						'decoded'    => $probe->decoded,
					],
					'request' => $req,
				]);

				return ['probe' => $probe, 'request' => $req];
			}

			if($index >= 0) {
				$methods[$index]['last_error'] = (string) ($probe->error ?? __('Запрос не выполнен'));
			}

			$last  = $probe;
			$retry = $index >= 0 && ($probe->http_code === 401 || $probe->http_code === 403);

			if(!$retry) {
				break;
			}
		}

		$donor->replaceAuthPool(['random' => $pool['random'], 'methods' => $methods]);

		return ['probe' => $last, 'request' => $lastReq];
	}

	/**
	 * Снимок запроса для окна черновика: без открытых секретов.
	 *
	 * @param   array{url?:string,method?:string,headers?:list<string>,body?:mixed}  $request
	 *
	 * @return array{url:string,method:string,headers:list<string>,body:mixed}
	 */
	public static function maskRequestPreview(array $request): array {
		return [
			'url'     => self::maskPreviewUrl((string) ($request['url'] ?? '')),
			'method'  => strtoupper((string) ($request['method'] ?? 'GET')),
			'headers' => self::maskPreviewHeaders($request['headers'] ?? []),
			'body'    => self::maskPreviewBody($request['body'] ?? NULL),
		];
	}

	/**
	 * Маскировка текста (тело ответа / фрагменты) для окна черновика.
	 *
	 * @param   string  $text  Текстовая строка.
	 *
	 * @return string Строковый результат.
	 */
	public static function maskPreviewText(string $text): string {
		$trimmed = trim($text);

		if($trimmed === '') {
			return $text;
		}

		if (str_starts_with($trimmed, 'CAPTCHA_MANUAL:')) {
			return $trimmed;
		}

		$decoded = json_decode($trimmed, true);

		if(is_array($decoded)) {
			$masked = self::maskBodyTree($decoded);
			$json   = json_encode($masked, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

			return is_string($json)? $json : '***';
		}

		if(preg_match('/(api[_-]?key|access[_-]?key|token|secret|password|authorization|bearer\s+\S+)/i', $text) === 1) {
			return '***';
		}

		return $text;
	}

	/**
	 * Маскирует секреты в URL превью.
	 *
	 * @param   string  $url  URL для проверки или запроса.
	 *
	 * @return string Строковый результат.
	 */
	private static function maskPreviewUrl(string $url): string {
		$parts = parse_url($url);

		if(!is_array($parts)) {
			return $url;
		}

		$rebuild = '';

		if(isset($parts['scheme'])) {
			$rebuild .= $parts['scheme'] . '://';
		}

		if(isset($parts['user']) || isset($parts['pass'])) {
			$rebuild .= '***:***@';
		}

		$rebuild .= $parts['host'] ?? '';

		if(isset($parts['port'])) {
			$rebuild .= ':' . $parts['port'];
		}

		$rebuild .= $parts['path'] ?? '';

		if(isset($parts['query'])) {
			parse_str((string) $parts['query'], $query);
			$query = is_array($query)? self::maskBodyTree($query) : [];
			$qs    = http_build_query($query);

			if($qs !== '') {
				$rebuild .= '?' . $qs;
			}
		}

		if(isset($parts['fragment']) && (string) $parts['fragment'] !== '') {
			$rebuild .= '#***';
		}

		return $rebuild !== ''? $rebuild : $url;
	}

	/**
	 * Маскировка дерева образца для ответа черновика (не для записи в БД).
	 *
	 * @param   array<string, mixed>  $tree
	 *
	 * @return array<string, mixed>
	 */
	public static function maskSampleTree(array $tree): array {
		return self::maskBodyTree($tree);
	}

	/**
	 * Маскирует секреты в заголовках предпросмотра.
	 *
	 * @param   mixed  $headers  HTTP-заголовки.
	 *
	 * @return array
	 */
	private static function maskPreviewHeaders(mixed $headers): array {
		$out = [];

		foreach(is_array($headers)? $headers : [] as $line) {
			$line = (string) $line;

			if(preg_match('/^(Authorization|Proxy-Authorization|Cookie|Set-Cookie)\s*:/i', $line) === 1) {
				$out[] = preg_replace('/^([^:]+:\s*).+$/s', '$1***', $line) ?? ($line);
				continue;
			}

			if(preg_match('/^([^:]+):\s*(.+)$/s', $line, $m) === 1 && self::isSecretKey($m[1])) {
				$out[] = $m[1] . ': ***';
				continue;
			}

			$out[] = $line;
		}

		return array_values($out);
	}

	/**
	 * Маскирует секреты в теле превью ответа.
	 *
	 * @param   mixed  $body  Тело ответа или запроса.
	 *
	 * @return mixed Значение типа mixed.
	 */
	private static function maskPreviewBody(mixed $body): mixed {
		if(is_array($body)) {
			return self::maskBodyTree($body);
		}

		if(!is_string($body)) {
			return $body;
		}

		return self::maskPreviewText($body);
	}

	/**
	 * Маскирует секреты во вложенном теле.
	 *
	 * @param   array  $tree  Дерево ответа.
	 *
	 * @return array
	 */
	private static function maskBodyTree(array $tree): array {
		$out = [];

		foreach($tree as $key => $value) {
			if(self::isSecretKey((string) $key)) {
				$out[$key] = '***';
				continue;
			}

			$out[$key] = is_array($value)? self::maskBodyTree($value) : $value;
		}

		return $out;
	}

	/**
	 * Определяет, является ли ключ настроек секретом.
	 *
	 * @param   string  $key  Ключ настройки или кэша.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	private static function isSecretKey(string $key): bool {
		return preg_match(
			'/(api[_-]?key|access[_-]?key|client[_-]?secret|token|secret|password|passwd|authorization|auth|cookie|csrf)/i',
			$key,
		) === 1;
	}

}
