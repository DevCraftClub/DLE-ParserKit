<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Services\Captcha\CaptchaGate;
use DevCraft\Modules\ParserKit\Services\Dto\ProbeResult;
use DevCraft\Modules\ParserKit\Services\Proxy\ProxyCurlOptions;

/**
 * HTTP-загрузка URL донора с лимитами из настроек модуля.
 */
final class ProbeService {

	/** @var array<string, list<string>|null> кэш DNS на жизнь экземпляра (один опрос) */
	private array $dnsCache = [];

	/**
	 * Выполняет HTTP-запрос к URL донора и возвращает ProbeResult.
	 *
	 * @param   string  $url      URL для проверки или запроса.
	 * @param   array   $options  Дополнительные опции.
	 *
	 * @return ProbeResult Значение типа ProbeResult.
	 */
	public function fetch(string $url, array $options): ProbeResult {
		$blocked = $this->urlBlockReason($url);

		if ($blocked !== NULL) {
			return new ProbeResult(
				status: 'error',
				error : $blocked,
			);
		}

		$timeout   = max(1, min(60, (int) ($options['timeout_sec'] ?? 30)));
		$maxBytes  = max(1024, min(16_777_216, (int) ($options['max_bytes'] ?? 2_097_152)));
		$userAgent = trim((string) ($options['user_agent'] ?? 'DLE-ParserKit/210.1.1'));
		$started   = hrtime(TRUE);

		try {
			$body = $this->download($url, $timeout, $maxBytes, $userAgent, $options);
			$body = $this->maybeSolveCaptchaAndRetry($url, $body, $timeout, $maxBytes, $userAgent, $options);
			$elapsed = (int) round((hrtime(TRUE) - $started) / 1_000_000);

			if ($body === '') {
				return new ProbeResult(
					status    : 'error',
					error     : __('Пустой ответ сервера'),
					elapsed_ms: $elapsed,
				);
			}

			[$format, $decoded] = $this->inspectBody($body);
			$rpcError = $this->jsonRpcErrorMessage($decoded);

			if ($rpcError !== NULL) {
				return new ProbeResult(
					status    : 'error',
					format    : 'json',
					body      : $body,
					error     : $rpcError,
					elapsed_ms: $elapsed,
					decoded   : $decoded,
				);
			}

			return new ProbeResult(
				status    : 'success',
				format    : $format,
				body      : $body,
				elapsed_ms: $elapsed,
				decoded   : $decoded,
			);
		} catch (\Throwable $e) {
			$elapsed = (int) round((hrtime(TRUE) - $started) / 1_000_000);

			return new ProbeResult(
				status    : 'error',
				error     : $this->publicError($e),
				elapsed_ms: $elapsed,
				http_code : (int) $e->getCode(),
			);
		}
	}

	/**
	 * Короткий текст для UI/БД без сырых деталей исключения.
	 *
	 * @param   \Throwable  $e  Параметр метода.
	 *
	 * @return string Строковый результат.
	 */
	public function publicError(\Throwable $e): string {
		$code = (int) $e->getCode();

		if ($code >= 400 && $code < 600) {
			return __('Сервер ответил ошибкой. Код: ') . $code;
		}

		$msg = trim($e->getMessage());

		if ($msg === '') {
			return __('Запрос не выполнен');
		}

		// Уже наши короткие сообщения оставляем; прочее — общая формулировка.
		$known = [
			__('URL должен быть абсолютным http(s)'),
			__('Адрес указывает на закрытую сеть'),
			__('Пустой ответ сервера'),
			__('Файл больше допустимого размера'),
			__('Ответ сервера слишком большой'),
			__('Не удалось инициализировать curl'),
			__('Не удалось открыть URL'),
			__('Ошибка HTTP-запроса'),
			__('Нужен curl для безопасных запросов к донору'),
		];

		foreach ($known as $needle) {
			if ($msg === $needle || str_starts_with($msg, $needle)) {
				return $this->clip($msg);
			}
		}

		// Без куска тела ответа / текста RPC — только общая фраза (+ код, если есть).
		if (str_starts_with($msg, __('Сервер ответил ошибкой'))) {
			if (preg_match('/Код:\s*(\d+)/u', $msg, $match) === 1) {
				return __('Сервер ответил ошибкой. Код: ') . $match[1];
			}

			return __('Сервер ответил ошибкой');
		}

		if (str_starts_with($msg, __('Удалённый API вернул ошибку'))) {
			return __('Удалённый API вернул ошибку');
		}

		if (str_starts_with($msg, 'CAPTCHA_MANUAL:')) {
			return $this->clip($msg);
		}

		if (str_contains($msg, '2captcha') || str_contains($msg, 'капч') || str_contains($msg, 'Капч')) {
			return $this->clip($msg);
		}

		return __('Запрос не выполнен');
	}

	/**
	 * При капче в теле — пауза, решение сервисом и один повтор запроса с токеном.
	 */
	private function maybeSolveCaptchaAndRetry(
		string $url,
		string $body,
		int    $timeout,
		int    $maxBytes,
		string $userAgent,
		array  $options,
	): string {
		if (!empty($options['captcha_skip'])) {
			return $body;
		}

		$token = (new CaptchaGate())->resolveIfPresent($body, $url, $options);

		if ($token === NULL || $token === '') {
			return $body;
		}

		$retry               = $options;
		$retry['captcha_token'] = $token;
		$retry['captcha_skip']  = TRUE;
		$retry['http_headers']  = $this->headersWithCaptchaToken(
			(array) ($options['http_headers'] ?? []),
			$token,
		);

		return $this->download($url, $timeout, $maxBytes, $userAgent, $retry);
	}

	/**
	 * @param   list<string>  $headers
	 *
	 * @return list<string>
	 */
	private function headersWithCaptchaToken(array $headers, string $token): array {
		$headers[] = 'g-recaptcha-response: ' . str_replace(["\r", "\n"], '', $token);
		$headers[] = 'cf-turnstile-response: ' . str_replace(["\r", "\n"], '', $token);

		return $headers;
	}

	/**
	 * Проверяет корректность URL.
	 *
	 * @param   string  $url  URL для проверки или запроса.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	private function isValidUrl(string $url): bool {
		if (!filter_var($url, FILTER_VALIDATE_URL)) {
			return FALSE;
		}

		$scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

		return in_array($scheme, ['http', 'https'], TRUE);
	}

	/**
	 * NULL — адрес допустим; иначе короткий текст ошибки.
	 *
	 * @param   string  $url  URL для проверки или запроса.
	 *
	 * @return ?string Значение типа string или null.
	 */
	public function urlBlockReason(string $url): ?string {
		if (!$this->isValidUrl($url)) {
			return __('URL должен быть абсолютным http(s)');
		}

		$host = $this->normalizeHost((string) parse_url($url, PHP_URL_HOST));

		if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
			return __('Адрес указывает на закрытую сеть');
		}

		if (filter_var($host, FILTER_VALIDATE_IP)) {
			return $this->isBlockedIp($host) ? __('Адрес указывает на закрытую сеть') : NULL;
		}

		$records = $this->dnsRecords($host);

		// Пустой/сбойный DNS не блокируем здесь — итоговый IP после запроса (assertResolvedHost).
		if ($records === NULL || $records === []) {
			return NULL;
		}

		// Блокируем только если нет ни одного публичного IP (AAAA ::ffff:… не должна рушить A).
		$hasPublic = FALSE;

		foreach ($records as $ip) {
			if (!$this->isBlockedIp($ip)) {
				$hasPublic = TRUE;
				break;
			}
		}

		return $hasPublic ? NULL : __('Адрес указывает на закрытую сеть');
	}

	/**
	 * A/AAAA-записи хоста для проверки SSRF.
	 *
	 * @param   string  $host  Имя хоста.
	 *
	 * @return ?array
	 */
	private function dnsRecords(string $host): ?array {
		$key = strtolower($host);

		if (array_key_exists($key, $this->dnsCache)) {
			return $this->dnsCache[$key];
		}

		$failed = FALSE;
		set_error_handler(static function () use (&$failed): bool {
			$failed = TRUE;

			return TRUE;
		});

		try {
			$records = dns_get_record($host, DNS_A + DNS_AAAA);
		} finally {
			restore_error_handler();
		}

		if ($failed || $records === FALSE) {
			return $this->dnsCache[$key] = NULL;
		}

		if (!is_array($records)) {
			return $this->dnsCache[$key] = [];
		}

		$out = [];

		foreach ($records as $row) {
			$ip = (string) ($row['ip'] ?? $row['ipv6'] ?? '');

			if ($ip !== '') {
				$out[] = $ip;
			}
		}

		return $this->dnsCache[$key] = $out;
	}

	/**
	 * Повторная проверка хоста/IP после ответа (DNS-rebinding / итоговый URL).
	 *
	 * @param   string  $url        URL для проверки или запроса.
	 * @param   string  $primaryIp  Строковое значение.
	 *
	 * @return void Ничего не возвращает.
	 */
	public function assertResolvedHost(string $url, string $primaryIp = ''): void {
		$blocked = $this->urlBlockReason($url);

		if ($blocked !== NULL) {
			throw new \RuntimeException($blocked);
		}

		if ($primaryIp !== '' && $this->isBlockedIp($primaryIp)) {
			throw new \RuntimeException(__('Адрес указывает на закрытую сеть'));
		}
	}

	/** @var list<string> */
	private const array EXTRA_BLOCKED_V4 = ['100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15'];

	/** @var list<string> */
	private const array EXTRA_BLOCKED_V6 = ['64:ff9b::/96', '64:ff9b:1::/48', '2002::/16', '2001::/32', 'fec0::/10'];

	private function isBlockedIp(string $ip): bool {
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)) {
				return TRUE;
			}

			foreach (self::EXTRA_BLOCKED_V4 as $cidr) {
				if ($this->ipInCidr($ip, $cidr)) {
					return TRUE;
				}
			}

			return FALSE;
		}

		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			$mapped = $this->ipv4FromMapped($ip);

			if ($mapped !== NULL) {
				return $this->isBlockedIp($mapped);
			}

			$embedded = $this->ipv4FromNat64Or6to4($ip);

			if ($embedded !== NULL && $this->isBlockedIp($embedded)) {
				return TRUE;
			}

			$lower = strtolower($ip);

			if ($lower === '::1' || str_starts_with($lower, 'fc') || str_starts_with($lower, 'fd') || str_starts_with($lower, 'fe80')) {
				return TRUE;
			}

			foreach (self::EXTRA_BLOCKED_V6 as $cidr) {
				if ($this->ipInCidr($ip, $cidr)) {
					return TRUE;
				}
			}

			return !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE);
		}

		return TRUE;
	}

	/**
	 * NAT64 / 6to4 → вложенный IPv4 или null.
	 *
	 * @param   string  $ip  IP-адрес.
	 *
	 * @return ?string Значение типа string или null.
	 */
	private function ipv4FromNat64Or6to4(string $ip): ?string {
		$bin = @inet_pton(strtolower(trim($ip)));

		if ($bin === false || strlen($bin) !== 16) {
			return NULL;
		}

		// 2002::/16 — 6to4, IPv4 в байтах 2–5
		if ($bin[0] === "\x20" && $bin[1] === "\x02") {
			$v4 = ord($bin[2]) . '.' . ord($bin[3]) . '.' . ord($bin[4]) . '.' . ord($bin[5]);

			return filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: NULL;
		}

		// 64:ff9b::/96 — NAT64, IPv4 в последних 4 байтах
		if (substr($bin, 0, 12) === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00") {
			$v4 = ord($bin[12]) . '.' . ord($bin[13]) . '.' . ord($bin[14]) . '.' . ord($bin[15]);

			return filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: NULL;
		}

		return NULL;
	}

	/**
	 * Проверяет, входит ли IP в сеть CIDR.
	 *
	 * @param   string  $ip    IP-адрес.
	 * @param   string  $cidr  Сеть в нотации CIDR.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	private function ipInCidr(string $ip, string $cidr): bool {
		[$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, '');
		$bitsInt         = (int) $bits;
		$ipBin           = @inet_pton($ip);
		$netBin          = @inet_pton($subnet);

		if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin) || $bitsInt < 0) {
			return FALSE;
		}

		$len = strlen($ipBin);
		$max = $len * 8;

		if ($bitsInt > $max) {
			return FALSE;
		}

		$bytes = intdiv($bitsInt, 8);
		$rem   = $bitsInt % 8;

		if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
			return FALSE;
		}

		if ($rem === 0) {
			return TRUE;
		}

		$mask = (~((1 << (8 - $rem)) - 1)) & 0xff;

		return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
	}

	/**
	 * IPv4-mapped IPv6 (::ffff:a.b.c.d / ::ffff:xxxx:yyyy) → IPv4 или null.
	 *
	 * @param   string  $ip  IP-адрес.
	 *
	 * @return ?string Значение типа string или null.
	 */
	private function ipv4FromMapped(string $ip): ?string {
		$lower = strtolower(trim($ip));

		if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/', $lower, $m) === 1) {
			return filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? : NULL;
		}

		if (preg_match('/^::ffff:([0-9a-f]{1,4}):([0-9a-f]{1,4})$/', $lower, $m) === 1) {
			$hi = hexdec($m[1]);
			$lo = hexdec($m[2]);
			$v4 = (($hi >> 8)&0xff) . '.' . ($hi&0xff) . '.' . (($lo >> 8)&0xff) . '.' . ($lo&0xff);

			return filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? : NULL;
		}

		return NULL;
	}

	/**
	 * Загружает тело ответа донора.
	 *
	 * @param   string  $url  URL.
	 * @param   array   $options  Опции HTTP/опроса.
	 *
	 * @return string
	 */
	public function fetchBody(string $url, array $options): string {
		$blocked = $this->urlBlockReason($url);

		if ($blocked !== NULL) {
			throw new \RuntimeException($blocked);
		}

		$timeout   = max(1, min(60, (int) ($options['timeout_sec'] ?? 30)));
		$maxBytes  = max(1024, min(16_777_216, (int) ($options['max_bytes'] ?? 2_097_152)));
		$userAgent = trim((string) ($options['user_agent'] ?? 'DLE-ParserKit/210.1.1'));
		$body      = $this->download($url, $timeout, $maxBytes, $userAgent, $options, TRUE);

		if ($body === '') {
			throw new \RuntimeException(__('Пустой ответ сервера'));
		}

		return $body;
	}

	/**
	 * Скачивает тело по URL с политикой ProbeService.
	 *
	 * @param   string  $url  URL.
	 * @param   int     $timeout
	 * @param   int     $maxBytes
	 * @param   string  $userAgent
	 * @param   array   $options  Опции HTTP/опроса.
	 * @param   bool    $rejectOversize
	 *
	 * @return string
	 */
	private function download(string $url, int $timeout, int $maxBytes, string $userAgent, array $options, bool $rejectOversize = FALSE): string {
		$method = strtoupper(trim((string) ($options['http_method'] ?? 'GET')));

		if (!in_array($method, ['GET', 'POST'], TRUE)) {
			$method = 'GET';
		}

		$body    = $method === 'POST' && is_string($options['request_body'] ?? NULL) ? $options['request_body'] : NULL;
		$headers = $this->headerLines($options, $method, $body);
		$proxy   = is_array($options['proxy'] ?? NULL) ? $options['proxy'] : ['mode' => 'off'];

		if (!function_exists('curl_init')) {
			throw new \RuntimeException(__('Нужен curl для безопасных запросов к донору'));
		}

		return $this->downloadCurl($url, $timeout, $maxBytes, $userAgent, $headers, $rejectOversize, $method, $body, $proxy);
	}

	/**
	 * Строки HTTP-заголовков из схемы.
	 *
	 * @param   array    $options  Опции HTTP/опроса.
	 * @param   string   $method  HTTP-метод или способ входа.
	 * @param   ?string  $body  Тело запроса или ответа.
	 *
	 * @return array
	 */
	private function headerLines(array $options, string $method = 'GET', ?string $body = NULL): array {
		$out            = [];
		$hasContentType = FALSE;

		foreach ((array) ($options['http_headers'] ?? []) as $line) {
			$line = str_replace(["\r", "\n"], '', trim((string) $line));

			if ($line === '') {
				continue;
			}

			if (stripos($line, 'Content-Type:') === 0) {
				$hasContentType = TRUE;
			}

			$out[] = $line;
		}

		// POST без Content-Type: JSON-тело (в т.ч. скаляр) → application/json.
		if ($method === 'POST' && $body !== NULL && $body !== '' && !$hasContentType) {
			$out[] = $this->looksLikeJson($body)
				? 'Content-Type: application/json'
				: 'Content-Type: application/x-www-form-urlencoded';
		}

		return $out;
	}

	/**
	 * Проверяет, похожа ли строка на JSON.
	 *
	 * @param   string  $body  Тело ответа или запроса.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	private function looksLikeJson(string $body): bool {
		if (function_exists('json_validate')) {
			return json_validate($body);
		}

		json_decode($body);

		return json_last_error() === JSON_ERROR_NONE;
	}

	/**
	 * Формат и разобранный JSON (если есть) за один проход.
	 *
	 * @param   string  $body  Тело ответа или запроса.
	 *
	 * @return array Массив результата.
	 */
	private function inspectBody(string $body): array {
		$trim = ltrim($body);

		if ($trim === '') {
			return ['unknown', NULL];
		}

		if ($trim[0] === '{' || $trim[0] === '[') {
			$decoded = json_decode($trim, TRUE);

			if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
				return ['json', $decoded];
			}

			return ['unknown', NULL];
		}

		if (str_starts_with($trim, '<')) {
			if (stripos($trim, '<feed') !== FALSE) {
				return ['atom', NULL];
			}

			if (stripos($trim, '<rss') !== FALSE) {
				return ['rss', NULL];
			}

			return ['xml', NULL];
		}

		return ['unknown', NULL];
	}

	/**
	 * Сообщение об ошибке JSON-RPC или NULL, если это не ошибка RPC.
	 *
	 * @param   ?array  $decoded  Массив параметров.
	 *
	 * @return ?string Значение типа string или null.
	 */
	private function jsonRpcErrorMessage(?array $decoded): ?string {
		if (!is_array($decoded) || !array_key_exists('jsonrpc', $decoded)) {
			return NULL;
		}

		$error = $decoded['error'] ?? NULL;

		if (!is_array($error)) {
			return NULL;
		}

		$message = $error['message'] ?? NULL;
		$code    = $error['code'] ?? NULL;
		$parts   = [__('Удалённый API вернул ошибку')];

		if (is_string($message) && trim($message) !== '') {
			$parts[] = $this->clip(trim($message));
		}

		if (is_int($code) || (is_string($code) && $code !== '')) {
			$parts[] = '(' . $code . ')';
		}

		return implode(' ', $parts);
	}

	/**
	 * Хост без квадратных скобок IPv6, в нижнем регистре, без хвостовых точек FQDN.
	 *
	 * @param   string  $host  Строковое значение.
	 *
	 * @return string Строковый результат.
	 */
	private function normalizeHost(string $host): string {
		$host = strtolower(trim($host));

		if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
			$host = substr($host, 1, -1);
		}

		return rtrim($host, '.');
	}

	/**
	 * Опции curl для DNS-pinning.
	 *
	 * @param   string  $url  URL.
	 *
	 * @return string
	 */
	public function curlResolvePin(string $url): string {
		$parts = parse_url($url);

		if (!is_array($parts)) {
			throw new \RuntimeException(__('URL должен быть абсолютным http(s)'));
		}

		$host   = $this->normalizeHost((string) ($parts['host'] ?? ''));
		$scheme = strtolower((string) ($parts['scheme'] ?? ''));

		if ($host === '' || !in_array($scheme, ['http', 'https'], TRUE)) {
			throw new \RuntimeException(__('URL должен быть абсолютным http(s)'));
		}

		$port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

		if (filter_var($host, FILTER_VALIDATE_IP)) {
			if ($this->isBlockedIp($host)) {
				throw new \RuntimeException(__('Адрес указывает на закрытую сеть'));
			}

			$ip = $host;
		} else {
			$records = $this->dnsRecords($host);

			if ($records === NULL || $records === []) {
				$fallback = gethostbynamel($host);
				$records  = is_array($fallback) ? $fallback : [];
			}

			$ip = NULL;

			foreach ($records as $candidate) {
				$candidate = (string) $candidate;

				if ($candidate !== '' && !$this->isBlockedIp($candidate)) {
					$ip = $candidate;

					break;
				}
			}

			if ($ip === NULL) {
				throw new \RuntimeException(__('Адрес указывает на закрытую сеть'));
			}
		}

		$addr        = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $ip . ']' : $ip;
		$resolveHost = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $host . ']' : $host;

		return $resolveHost . ':' . $port . ':' . $addr;
	}

	/**
	 * Низкоуровневая загрузка через curl с лимитами.
	 *
	 * @param   string   $url  URL.
	 * @param   int      $timeout
	 * @param   int      $maxBytes
	 * @param   string   $userAgent
	 * @param   array    $headers  HTTP-заголовки.
	 * @param   bool     $rejectOversize
	 * @param   string   $method  HTTP-метод или способ входа.
	 * @param   ?string  $body  Тело запроса или ответа.
	 *
	 * @return string
	 */
	private function downloadCurl(
		string  $url,
		int     $timeout,
		int     $maxBytes,
		string  $userAgent,
		array   $headers = [],
		bool    $rejectOversize = FALSE,
		string  $method = 'GET',
		?string $body = NULL,
		array   $proxy = ['mode' => 'off'],
	): string {
		$currentUrl   = $url;
		$hopHeaders   = $headers;
		$buffer       = '';
		$deadlineNs   = hrtime(true) + max(1, $timeout) * 1_000_000_000;
		$proxyOpts    = (new ProxyCurlOptions())->forMode($proxy);

		for ($hop = 0; $hop <= 3; $hop++) {
			$remainingSec = (int) max(1, (int) ceil(($deadlineNs - hrtime(true)) / 1_000_000_000));

			if (hrtime(true) >= $deadlineNs) {
				throw new \RuntimeException(__('Превышено время ожидания ответа'));
			}

			$blocked = $this->urlBlockReason($currentUrl);

			if ($blocked !== NULL) {
				throw new \RuntimeException($blocked);
			}

			$resolve = $this->curlResolvePin($currentUrl);
			$ch      = curl_init($currentUrl);

			if ($ch === FALSE) {
				throw new \RuntimeException(__('Не удалось инициализировать curl'));
			}

			$buffer     = '';
			$oversize   = FALSE;
			$redirectTo = NULL;
			$hopMethod  = $hop === 0 ? $method : 'GET';
			$hopBody    = $hop === 0 ? $body : NULL;

			$opts = [
				CURLOPT_RETURNTRANSFER => FALSE,
				CURLOPT_FOLLOWLOCATION => FALSE,
				CURLOPT_TIMEOUT        => $remainingSec,
				CURLOPT_CONNECTTIMEOUT => min(10, $remainingSec),
				CURLOPT_USERAGENT      => $userAgent,
				CURLOPT_HTTPHEADER     => $hopHeaders,
				CURLOPT_SSL_VERIFYPEER => TRUE,
				CURLOPT_CUSTOMREQUEST  => $hopMethod,
				CURLOPT_PROTOCOLS      => CURLPROTO_HTTP|CURLPROTO_HTTPS,
				CURLOPT_RESOLVE        => [$resolve],
				CURLOPT_WRITEFUNCTION  => static function ($handle, string $chunk) use (&$buffer, $maxBytes, &$oversize): int {
					$len = strlen($chunk);

					if (strlen($buffer) + $len > $maxBytes) {
						$allowed = $maxBytes - strlen($buffer);

						if ($allowed > 0) {
							$buffer .= substr($chunk, 0, $allowed);
						}

						$oversize = TRUE;

						return 0;
					}

					$buffer .= $chunk;

					return $len;
				},
				CURLOPT_HEADERFUNCTION => static function ($handle, string $headerLine) use (&$redirectTo): int {
					if (preg_match('/^Location:\s*(.+)$/i', $headerLine, $match) === 1) {
						$redirectTo = trim($match[1]);
					}

					return strlen($headerLine);
				},
			];

			if ($hopMethod === 'POST') {
				$opts[CURLOPT_POSTFIELDS] = $hopBody ?? '';
			}

			if ($proxyOpts !== []) {
				foreach ($proxyOpts as $optKey => $optVal) {
					$opts[$optKey] = $optVal;
				}
			}

			// DevCraft ParserKitExtended: start
			// якорь: доп. CURLOPT прокси / провайдер перед curl_setopt_array
			// DevCraft ParserKitExtended: end

			curl_setopt_array($ch, $opts);

			$ok        = curl_exec($ch);
			$code      = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$effective = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
			$primaryIp = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);
			curl_close($ch);

			$this->assertResolvedHost($effective !== '' ? $effective : $currentUrl, $primaryIp);

			if ($oversize) {
				throw new \RuntimeException($rejectOversize ? __('Файл больше допустимого размера') : __('Ответ сервера слишком большой'));
			}

			if ($ok === FALSE) {
				throw new \RuntimeException(__('Ошибка HTTP-запроса'));
			}

			if ($code >= 300 && $code < 400 && $redirectTo !== NULL && $redirectTo !== '') {
				$nextUrl    = $this->absolutizeRedirect($effective !== '' ? $effective : $currentUrl, $redirectTo);
				$hopHeaders = $this->headersForRedirect($hopHeaders, $effective !== '' ? $effective : $currentUrl, $nextUrl);
				$currentUrl = $nextUrl;

				continue;
			}

			if ($code >= 400) {
				throw new \RuntimeException($this->httpFailure($code, $buffer), $code);
			}

			return $buffer;
		}

		throw new \RuntimeException(__('Ошибка HTTP-запроса'));
	}

	/**
	 * На другой origin — без секретных заголовков (ключ входа, cookie и т.п.).
	 *
	 * @param   list<string>  $headers
	 *
	 * @return list<string>
	 */
	public function headersForRedirect(array $headers, string $fromUrl, string $toUrl): array {
		if ($this->sameOrigin($fromUrl, $toUrl)) {
			return $headers;
		}

		$safe = ['accept', 'accept-language', 'content-type'];
		$out  = [];

		foreach ($headers as $line) {
			$line = trim($line);

			if ($line === '' || !str_contains($line, ':')) {
				continue;
			}

			$name = strtolower(trim(strstr($line, ':', TRUE) ? : ''));

			if (in_array($name, $safe, TRUE)) {
				$out[] = $line;
			}
		}

		return $out;
	}

	/**
	 * Проверяет, что URL того же происхождения, что и база.
	 *
	 * @param   string  $a  Строковое значение.
	 * @param   string  $b  Строковое значение.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	private function sameOrigin(string $a, string $b): bool {
		$pa = parse_url($a);
		$pb = parse_url($b);

		if (!is_array($pa) || !is_array($pb)) {
			return FALSE;
		}

		$schemeA = strtolower((string) ($pa['scheme'] ?? ''));
		$schemeB = strtolower((string) ($pb['scheme'] ?? ''));
		$hostA   = strtolower((string) ($pa['host'] ?? ''));
		$hostB   = strtolower((string) ($pb['host'] ?? ''));
		$portA   = (int) ($pa['port'] ?? ($schemeA === 'https' ? 443 : 80));
		$portB   = (int) ($pb['port'] ?? ($schemeB === 'https' ? 443 : 80));

		return $schemeA !== '' && $schemeA === $schemeB && $hostA !== '' && $hostA === $hostB && $portA === $portB;
	}

	/**
	 * Превращает относительный Location в абсолютный URL.
	 *
	 * @param   string  $currentUrl
	 * @param   string  $location
	 *
	 * @return string
	 */
	public function absolutizeRedirect(string $currentUrl, string $location): string {
		if (preg_match('#^https?://#i', $location) === 1) {
			return $location;
		}

		$parts = parse_url($currentUrl);

		if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
			return $location;
		}

		$origin = $parts['scheme'] . '://' . $parts['host']
		          . (isset($parts['port']) ? ':' . $parts['port'] : '');

		if (str_starts_with($location, '//')) {
			return $parts['scheme'] . ':' . $location;
		}

		if (str_starts_with($location, '/')) {
			return $origin . $location;
		}

		$basePath = (string) ($parts['path'] ?? '/');
		$dir      = str_contains($basePath, '/') ? substr($basePath, 0, (int) strrpos($basePath, '/') + 1) : '/';

		return $origin . $dir . $location;
	}

	/**
	 * Формирует описание сбоя HTTP-запроса.
	 *
	 * @param   int     $code  Целое число.
	 * @param   string  $body  Тело ответа или запроса.
	 *
	 * @return string Строковый результат.
	 */
	private function httpFailure(int $code, string $body): string {
		$detail  = $this->responseDetail($body);
		$message = __('Сервер ответил ошибкой. Код: ') . $code;

		return $detail !== '' ? $message . '. ' . $detail : $message;
	}

	/**
	 * Собирает краткое описание ответа HTTP.
	 *
	 * @param   string  $body  Тело ответа или запроса.
	 *
	 * @return string Строковый результат.
	 */
	private function responseDetail(string $body): string {
		$trim = trim($body);

		if ($trim === '') {
			return '';
		}

		$json = json_decode($trim, TRUE);

		if (is_array($json)) {
			foreach (['message', 'error', 'error_description', 'detail'] as $key) {
				$value = $json[$key] ?? NULL;

				if (is_string($value) && trim($value) !== '') {
					return $this->clip(trim($value));
				}

				if (is_array($value)) {
					$nested = $value['message'] ?? $value['error'] ?? '';

					if (is_string($nested) && trim($nested) !== '') {
						return $this->clip(trim($nested));
					}
				}
			}
		}

		$plain = trim(html_entity_decode(strip_tags($trim), ENT_QUOTES|ENT_HTML5, 'UTF-8'));
		$plain = preg_replace('/\s+/u', ' ', $plain);

		return $this->clip(trim((string) $plain));
	}

	/**
	 * Обрезает строку до заданной длины.
	 *
	 * @param   string  $text  Текстовая строка.
	 *
	 * @return string Строковый результат.
	 */
	private function clip(string $text): string {
		if ($text === '' || mb_strlen($text) <= 300) {
			return $text;
		}

		return mb_substr($text, 0, 300) . '…';
	}

}
