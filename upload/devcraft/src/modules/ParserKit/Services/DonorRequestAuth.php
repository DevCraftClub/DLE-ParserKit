<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use RuntimeException;

/**
 * Авторизация запроса к API донора: заголовки и параметр адреса.
 */
final class DonorRequestAuth {

	public const TYPES = ['none', 'bearer', 'basic', 'query', 'header', 'oauth2', 'body'];

	/**
	 * @param   array<string, mixed>  $raw
	 *
	 * @return array{
	 *     type:string,token:string,username:string,password:string,
	 *     param_name:string,param_value:string,header_name:string,header_value:string,
	 *     token_url:string,client_id:string,client_secret:string,scope:string
	 * }
	 */
	public function normalize(array $raw): array {
		$type = (string) ($raw['type'] ?? 'none');

		if(!in_array($type, self::TYPES, true)) {
			$type = 'none';
		}

		return [
			'id'            => $this->stableMethodId($raw),
			'type'          => $type,
			'name'          => $this->clean((string) ($raw['name'] ?? '')),
			'enabled'       => !array_key_exists('enabled', $raw) || !empty($raw['enabled']),
			'last_error'    => $this->clean((string) ($raw['last_error'] ?? '')),
			'token'         => $this->clean((string) ($raw['token'] ?? '')),
			'username'      => $this->clean((string) ($raw['username'] ?? '')),
			'password'      => $this->clean((string) ($raw['password'] ?? '')),
			'param_name'    => $this->clean((string) ($raw['param_name'] ?? '')),
			'param_value'   => $this->clean((string) ($raw['param_value'] ?? '')),
			'header_name'   => $this->clean((string) ($raw['header_name'] ?? '')),
			'header_value'  => $this->clean((string) ($raw['header_value'] ?? '')),
			'field_name'    => $this->clean((string) ($raw['field_name'] ?? '')),
			'field_value'   => $this->clean((string) ($raw['field_value'] ?? '')),
			'token_url'     => $this->clean((string) ($raw['token_url'] ?? '')),
			'client_id'     => $this->clean((string) ($raw['client_id'] ?? '')),
			'client_secret' => $this->clean((string) ($raw['client_secret'] ?? '')),
			'scope'         => $this->clean((string) ($raw['scope'] ?? '')),
		];
	}

	/**
	 * Стабильный id способа входа (round-trip из формы / файла).
	 *
	 * @param   array  $raw  Сырые входные данные.
	 *
	 * @return string Строковый результат.
	 */
	private function stableMethodId(array $raw): string {
		$id = $this->clean((string) ($raw['id'] ?? ''));

		if($id !== '' && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id) === 1) {
			return $id;
		}

		return bin2hex(random_bytes(8));
	}

	/**
	 * Набор способов входа. Старый один объект тоже принимается.
	 *
	 * @param   array<string, mixed>  $raw
	 *
	 * @return array{random:bool,methods:list<array<string, mixed>>}
	 */
	public function normalizePool(array $raw): array {
		if(!isset($raw['methods']) || !is_array($raw['methods'])) {
			return RequestSchemaLegacyCopy::poolFromAuth($raw);
		}

		$methods = [];

		foreach($raw['methods'] as $row) {
			if(!is_array($row)) {
				continue;
			}

			$method = $this->normalize($row);

			if($method['type'] === 'none') {
				continue;
			}

			$methods[] = $method;
		}

		return [
			'random'  => !empty($raw['random']),
			'methods' => $methods,
		];
	}

	/**
	 * Порядок попыток: без галки — как сохранено, с галкой — со случайного места по кругу.
	 * Каждый включённый способ один раз.
	 *
	 * @param   array{random?:bool,methods?:list<array<string, mixed>>}  $pool
	 *
	 * @return list<array{index:int,method:array<string, mixed>}>
	 */
	public function attemptOrder(array $pool): array {
		$pool = $this->normalizePool($pool);
		$enabled = [];

		foreach($pool['methods'] as $index => $method) {
			if(!empty($method['enabled'])) {
				$enabled[] = ['index' => $index, 'method' => $method];
			}
		}

		if($enabled === [] || empty($pool['random'])) {
			return $enabled;
		}

		$start = random_int(0, count($enabled) - 1);

		return array_values([...array_slice($enabled, $start), ...array_slice($enabled, 0, $start)]);
	}

	/**
	 * Поле, которое способ входа кладёт в тело. Пусто, если тип другой.
	 *
	 * @param   array<string, mixed>  $auth
	 *
	 * @return array{name:string,value:string}|null
	 */
	public function bodyField(array $auth): ?array {
		$auth = $this->openSecrets($this->normalize($auth));

		if($auth['type'] !== 'body' || $auth['field_name'] === '') {
			return NULL;
		}

		return [
			'name'  => $auth['field_name'],
			'value' => $auth['field_value'],
		];
	}

	/**
	 * Подставляет авторизацию в уже собранный адрес.
	 *
	 * @param   array<string, mixed>  $auth
	 * @param   array<string, mixed>  $options
	 *
	 * @return array{url:string,options:array<string, mixed>}
	 */
	public function apply(array $auth, string $url, array $options): array {
		$plan = $this->decorate($auth, $url);

		if(($plan['oauth'] ?? false) === true) {
			$token = $this->fetchAccessToken($this->openSecrets($this->normalize($auth)), $options);
			$plan['headers'][] = 'Authorization: Bearer ' . $token;
		}

		unset($plan['oauth']);
		$options['http_headers'] = $this->mergeHeaders(
			(array) ($options['http_headers'] ?? []),
			$plan['headers'],
		);

		return [
			'url'     => $plan['url'],
			'options' => $options,
		];
	}

	/**
	 * Сливает базовые и доп. заголовки без дублей имён.
	 *
	 * @param   array  $base
	 * @param   array  $authHeaders
	 *
	 * @return array
	 */
	private function mergeHeaders(array $base, array $authHeaders): array {
		$byName = [];
		$extra = [];

		foreach([$base, $authHeaders] as $batch) {
			foreach($batch as $line) {
				$line = str_replace(["\r", "\n"], '', trim((string) $line));

				if($line === '') {
					continue;
				}

				$pos = strpos($line, ':');

				if($pos === false) {
					$extra[] = $line;
					continue;
				}

				$byName[strtolower(substr($line, 0, $pos))] = $line;
			}
		}

		return array_values([...array_values($byName), ...$extra]);
	}

	/**
	 * Строит URL и заголовки по способу входа.
	 *
	 * @param   array   $auth  Способ входа.
	 * @param   string  $url  URL.
	 *
	 * @return array
	 */
	public function decorate(array $auth, string $url): array {
		$auth = $this->openSecrets($this->normalize($auth));

		return match ($auth['type']) {
			'bearer' => $this->bearer($url, $auth['token']),
			'basic'  => $this->basic($url, $auth['username'], $auth['password']),
			'query'  => $this->query($url, $auth['param_name'], $auth['param_value']),
			'header' => $this->header($url, $auth['header_name'], $auth['header_value']),
			'oauth2' => $this->oauthPlan($url, $auth),
			'body'   => $this->bodyPlan($url, $auth),
			default  => ['url' => $url, 'headers' => []],
		};
	}

	/**
	 * Шифрует секретные поля набора способов входа перед записью в БД.
	 *
	 * @param   array{random?:bool,methods?:list<array<string, mixed>>}  $pool
	 *
	 * @return array{random:bool,methods:list<array<string, mixed>>}
	 */
	public function sealPool(array $pool): array {
		$methods = [];

		foreach ($pool['methods'] ?? [] as $method) {
			if (!is_array($method)) {
				continue;
			}

			$methods[] = $this->sealSecrets($method);
		}

		return [
			'random'  => !empty($pool['random']),
			'methods' => $methods,
		];
	}

	/**
	 * Шифрует секретные поля способа входа.
	 *
	 * @param   array  $auth  Способ входа.
	 *
	 * @return array
	 */
	public function sealSecrets(array $auth): array {
		foreach (ConfigExchange::SECRET_KEYS as $key) {
			if (!isset($auth[$key]) || !is_string($auth[$key])) {
				continue;
			}

			$auth[$key] = SecretBox::seal($auth[$key]);
		}

		return $auth;
	}

	/**
	 * Расшифровывает секретные поля способа входа.
	 *
	 * @param   array  $auth  Способ входа.
	 *
	 * @return array
	 */
	public function openSecrets(array $auth): array {
		foreach (ConfigExchange::SECRET_KEYS as $key) {
			if (!isset($auth[$key]) || !is_string($auth[$key]) || $auth[$key] === '') {
				continue;
			}

			$auth[$key] = SecretBox::open($auth[$key]);
		}

		return $auth;
	}

	/**
	 * План Bearer-авторизации.
	 *
	 * @param   string  $url  URL.
	 * @param   string  $token  Секрет или Bearer-токен.
	 *
	 * @return array
	 */
	private function bearer(string $url, string $token): array {
		if($token === '') {
			throw new RuntimeException(__('Укажите ключ Bearer'));
		}

		return [
			'url'     => $url,
			'headers' => ['Authorization: Bearer ' . $token],
		];
	}

	/**
	 * План Basic-авторизации.
	 *
	 * @param   string  $url  URL.
	 * @param   string  $username  Имя пользователя.
	 * @param   string  $password  Пароль.
	 *
	 * @return array
	 */
	private function basic(string $url, string $username, string $password): array {
		if($username === '') {
			throw new RuntimeException(__('Укажите имя пользователя'));
		}

		return [
			'url'     => $url,
			'headers' => ['Authorization: Basic ' . base64_encode($username . ':' . $password)],
		];
	}

	/**
	 * План авторизации ключом в query-string.
	 *
	 * @param   string  $url  URL.
	 * @param   string  $name  Имя.
	 * @param   string  $value  Значение атрибута value.
	 *
	 * @return array
	 */
	private function query(string $url, string $name, string $value): array {
		if($name === '' || !preg_match('/^[A-Za-z0-9_.-]+$/', $name)) {
			throw new RuntimeException(__('Укажите имя параметра из букв, цифр, точки, _ или -'));
		}

		if($value === '') {
			throw new RuntimeException(__('Укажите значение параметра'));
		}

		return [
			'url'     => $this->appendQuery($url, $name, $value),
			'headers' => [],
		];
	}

	/**
	 * План авторизации своим заголовком.
	 *
	 * @param   string  $url  URL.
	 * @param   string  $name  Имя.
	 * @param   string  $value  Значение атрибута value.
	 *
	 * @return array
	 */
	private function header(string $url, string $name, string $value): array {
		if($name === '' || !preg_match('/^[A-Za-z0-9-]+$/', $name)) {
			throw new RuntimeException(__('Укажите имя заголовка из букв, цифр или -'));
		}

		if($value === '') {
			throw new RuntimeException(__('Укажите значение заголовка'));
		}

		return [
			'url'     => $url,
			'headers' => [$name . ': ' . $value],
		];
	}

	/**
	 * План авторизации через поле в теле.
	 *
	 * @param   string  $url  URL.
	 * @param   array   $auth  Способ входа.
	 *
	 * @return array
	 */
	private function bodyPlan(string $url, array $auth): array {
		if($auth['field_name'] === '') {
			throw new RuntimeException(__('Укажите имя поля в теле'));
		}

		return [
			'url'     => $url,
			'headers' => [],
		];
	}

	/**
	 * План OAuth2 (URL + флаг обмена кода).
	 *
	 * @param   string  $url  URL.
	 * @param   array   $auth  Способ входа.
	 *
	 * @return array
	 */
	private function oauthPlan(string $url, array $auth): array {
		$this->assertTokenUrl($auth['token_url']);

		if($auth['client_id'] === '' || $auth['client_secret'] === '') {
			throw new RuntimeException(__('Укажите идентификатор и секрет клиента'));
		}

		return [
			'url'     => $url,
			'headers' => [],
			'oauth'   => true,
		];
	}

	/**
	 * Получает OAuth2 access token.
	 *
	 * @param   array  $auth  Способ входа.
	 * @param   array  $options  Опции HTTP/опроса.
	 *
	 * @return string
	 */
	private function fetchAccessToken(array $auth, array $options): string {
		$fields = [
			'grant_type'    => 'client_credentials',
			'client_id'     => $auth['client_id'],
			'client_secret' => $auth['client_secret'],
		];

		if($auth['scope'] !== '') {
			$fields['scope'] = $auth['scope'];
		}

		$timeout = max(1, (int) ($options['timeout_sec'] ?? 30));
		[$code, $body] = $this->postForm($auth['token_url'], http_build_query($fields), $timeout);
		$decoded = json_decode($body, true);
		$token = is_array($decoded)? $this->clean((string) ($decoded['access_token'] ?? '')) : '';

		if($code >= 400 || $token === '') {
			throw new RuntimeException(__('Не удалось получить ключ OAuth2') . ($code > 0? ' (HTTP ' . $code . ')' : ''));
		}

		return $token;
	}

	/**
	 * POST form-urlencoded с лимитами ProbeService.
	 *
	 * @param   string  $url  URL.
	 * @param   string  $body  Тело запроса или ответа.
	 * @param   int     $timeout
	 *
	 * @return array
	 */
	private function postForm(string $url, string $body, int $timeout): array {
		if(!function_exists('curl_init')) {
			throw new RuntimeException(__('Нужен curl для безопасных запросов к донору'));
		}

		$ch = curl_init($url);

		if($ch === false) {
			throw new RuntimeException(__('Не удалось инициализировать curl'));
		}

		$maxBytes = 65_536;
		$buffer   = '';
		$oversize = false;
		$probe    = new ProbeService();
		$resolve  = $probe->curlResolvePin($url);
		$opts     = [
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => $body,
			CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			CURLOPT_RESOLVE        => [$resolve],
			CURLOPT_WRITEFUNCTION  => static function ($handle, string $chunk) use (&$buffer, $maxBytes, &$oversize): int {
				$len = strlen($chunk);

				if(strlen($buffer) + $len > $maxBytes) {
					$allowed = $maxBytes - strlen($buffer);

					if($allowed > 0) {
						$buffer .= substr($chunk, 0, $allowed);
					}

					$oversize = true;

					return 0;
				}

				$buffer .= $chunk;

				return $len;
			},
		];

		curl_setopt_array($ch, $opts);

		$ok        = curl_exec($ch);
		$code      = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$effective = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
		$primaryIp = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);
		curl_close($ch);

		$probe->assertResolvedHost($effective !== '' ? $effective : $url, $primaryIp);

		if($ok === false && !$oversize && $buffer === '') {
			throw new RuntimeException(__('Ошибка запроса ключа OAuth2'));
		}

		if($oversize) {
			throw new RuntimeException(__('Ответ OAuth2 слишком большой'));
		}

		return [$code, $buffer];
	}

	/**
	 * Проверяет, что URL токена допустим (схема и хост).
	 *
	 * @param   string  $url  URL для проверки или запроса.
	 *
	 * @return void Ничего не возвращает.
	 */
	private function assertTokenUrl(string $url): void {
		$blocked = (new ProbeService())->urlBlockReason($url);

		if($blocked !== NULL) {
			throw new RuntimeException($blocked === __('URL должен быть абсолютным http(s)')
				? __('Адрес выдачи ключа должен начинаться с http:// или https://')
				: $blocked);
		}
	}

	/**
	 * Добавляет пару ключ=значение к query-строке URL.
	 *
	 * @param   string  $url    URL для проверки или запроса.
	 * @param   string  $name   Имя записи.
	 * @param   string  $value  Значение для преобразования.
	 *
	 * @return string Строковый результат.
	 */
	private function appendQuery(string $url, string $name, string $value): string {
		$hash = '';
		$hashPos = strpos($url, '#');

		if($hashPos !== false) {
			$hash = substr($url, $hashPos);
			$url = substr($url, 0, $hashPos);
		}

		$pair = rawurlencode($name) . '=' . rawurlencode($value);
		$joiner = str_contains($url, '?')? '&' : '?';

		return $url . $joiner . $pair . $hash;
	}

	/**
	 * Очищает строку от опасных и лишних символов.
	 *
	 * @param   string  $value  Значение для преобразования.
	 *
	 * @return string Строковый результат.
	 */
	private function clean(string $value): string {
		return str_replace(["\r", "\n"], '', trim($value));
	}

}
