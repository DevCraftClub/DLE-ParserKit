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
	 * @param   array<string, mixed>  $raw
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
		$auth = $this->normalize($auth);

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
			$token = $this->fetchAccessToken($this->normalize($auth), $options);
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
	 * @param   list<string|mixed>  $base
	 * @param   list<string>        $authHeaders  побеждают при совпадении имени
	 *
	 * @return list<string>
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
	 * @param   array<string, mixed>  $auth
	 *
	 * @return array{url:string,headers:list<string>,oauth?:bool}
	 */
	public function decorate(array $auth, string $url): array {
		$auth = $this->normalize($auth);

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

	public static function selfCheck(): bool {
		$auth = new self();
		$bearer = $auth->decorate(['type' => 'bearer', 'token' => 'abc'], 'https://api.example/v1');

		if(($bearer['headers'][0] ?? '') !== 'Authorization: Bearer abc') {
			return false;
		}

		$basic = $auth->decorate(
			['type' => 'basic', 'username' => 'u', 'password' => 'p'],
			'https://api.example/v1',
		);

		if(($basic['headers'][0] ?? '') !== 'Authorization: Basic ' . base64_encode('u:p')) {
			return false;
		}

		$query = $auth->decorate(
			['type' => 'query', 'param_name' => 'api_key', 'param_value' => 'k v'],
			'https://api.example/v1?fmt=json',
		);

		if($query['url'] !== 'https://api.example/v1?fmt=json&api_key=' . rawurlencode('k v')) {
			return false;
		}

		$header = $auth->decorate(
			['type' => 'header', 'header_name' => 'X-Api-Key', 'header_value' => "a\r\nb"],
			'https://api.example/v1',
		);

		if(($header['headers'][0] ?? '') !== 'X-Api-Key: ab') {
			return false;
		}

		$none = $auth->decorate([], 'https://api.example/v1');

		if($none['url'] !== 'https://api.example/v1' || $none['headers'] !== []) {
			return false;
		}

		if($auth->normalize(['type' => 'nope'])['type'] !== 'none') {
			return false;
		}

		try {
			$auth->decorate(['type' => 'bearer', 'token' => ''], 'https://api.example/v1');

			return false;
		} catch(RuntimeException) {
			return true;
		}
	}

	/**
	 * @return array{url:string,headers:list<string>}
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
	 * @return array{url:string,headers:list<string>}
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
	 * @return array{url:string,headers:list<string>}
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
	 * @return array{url:string,headers:list<string>}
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
	 * @param   array{field_name:string}  $auth
	 *
	 * @return array{url:string,headers:list<string>}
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
	 * @param   array{token_url:string,client_id:string,client_secret:string}  $auth
	 *
	 * @return array{url:string,headers:list<string>,oauth:bool}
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
	 * @param   array{token_url:string,client_id:string,client_secret:string,scope:string}  $auth
	 * @param   array<string, mixed>  $options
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
	 * @return array{0:int,1:string}
	 */
	private function postForm(string $url, string $body, int $timeout): array {
		if(!function_exists('curl_init')) {
			throw new RuntimeException(__('Нужен curl для безопасных запросов к донору'));
		}

		$ch = curl_init($url);

		if($ch === false) {
			throw new RuntimeException(__('Не удалось инициализировать curl'));
		}

		$probe = new ProbeService();
		$resolve = $probe->curlResolvePin($url);
		$opts = [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => $body,
			CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			CURLOPT_RESOLVE        => [$resolve],
		];

		curl_setopt_array($ch, $opts);

		$raw = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$effective = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
		$primaryIp = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);
		curl_close($ch);

		$probe->assertResolvedHost($effective !== ''? $effective : $url, $primaryIp);

		if($raw === false) {
			throw new RuntimeException(__('Ошибка запроса ключа OAuth2'));
		}

		return [$code, (string) $raw];
	}

	private function assertTokenUrl(string $url): void {
		$blocked = (new ProbeService())->urlBlockReason($url);

		if($blocked !== NULL) {
			throw new RuntimeException($blocked === __('URL должен быть абсолютным http(s)')
				? __('Адрес выдачи ключа должен начинаться с http:// или https://')
				: $blocked);
		}
	}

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

	private function clean(string $value): string {
		return str_replace(["\r", "\n"], '', trim($value));
	}

}
