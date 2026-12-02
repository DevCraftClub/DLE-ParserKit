<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Services\Dto\ProbeResult;

/**
 * HTTP-загрузка URL донора с лимитами из настроек модуля.
 */
final class ProbeService {

	/**
	 * @param   array<string, mixed>  $options  timeout_sec, max_bytes, user_agent
	 */
	public function fetch(string $url, array $options): ProbeResult {
		if(!$this->isValidUrl($url)) {
			return new ProbeResult(
				status: 'error',
				error : __('URL должен быть абсолютным http(s)'),
			);
		}

		$timeout   = max(1, (int) ($options['timeout_sec'] ?? 30));
		$maxBytes  = max(1024, (int) ($options['max_bytes'] ?? 2097152));
		$userAgent = trim((string) ($options['user_agent'] ?? 'DLE-ParserKit/210.1.0'));
		$started   = hrtime(true);

		try {
			$body = $this->download($url, $timeout, $maxBytes, $userAgent, $options);
			$elapsed = (int) round((hrtime(true) - $started) / 1_000_000);

			if($body === '') {
				return new ProbeResult(
					status    : 'error',
					error     : __('Пустой ответ сервера'),
					elapsed_ms: $elapsed,
				);
			}

			return new ProbeResult(
				status    : 'success',
				format    : $this->detectFormat($body),
				body      : $body,
				elapsed_ms: $elapsed,
			);
		} catch(\Throwable $e) {
			$elapsed = (int) round((hrtime(true) - $started) / 1_000_000);

			return new ProbeResult(
				status    : 'error',
				error     : $e->getMessage(),
				elapsed_ms: $elapsed,
				http_code : $e->getCode(),
			);
		}
	}

	private function isValidUrl(string $url): bool {
		if(!filter_var($url, FILTER_VALIDATE_URL)) {
			return false;
		}

		$scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

		return in_array($scheme, ['http', 'https'], true);
	}

	/**
	 * @param   array<string, mixed>  $options  timeout_sec, max_bytes, user_agent
	 */
	public function fetchBody(string $url, array $options): string {
		if(!$this->isValidUrl($url)) {
			throw new \RuntimeException(__('URL должен быть абсолютным http(s)'));
		}

		$timeout   = max(1, (int) ($options['timeout_sec'] ?? 30));
		$maxBytes  = max(1024, (int) ($options['max_bytes'] ?? 2097152));
		$userAgent = trim((string) ($options['user_agent'] ?? 'DLE-ParserKit/210.1.0'));
		$body      = $this->download($url, $timeout, $maxBytes, $userAgent, $options, true);

		if($body === '') {
			throw new \RuntimeException(__('Пустой ответ сервера'));
		}

		return $body;
	}

	/**
	 * @param   array<string, mixed>  $options
	 */
	private function download(string $url, int $timeout, int $maxBytes, string $userAgent, array $options, bool $rejectOversize = false): string {
		$method = strtoupper(trim((string) ($options['http_method'] ?? 'GET')));

		if(!in_array($method, ['GET', 'POST'], true)) {
			$method = 'GET';
		}

		$body = $method === 'POST' && is_string($options['request_body'] ?? NULL)? $options['request_body'] : NULL;
		$headers = $this->headerLines($options, $method, $body);

		if(function_exists('curl_init')) {
			return $this->downloadCurl($url, $timeout, $maxBytes, $userAgent, $headers, $rejectOversize, $method, $body);
		}

		return $this->downloadStream($url, $timeout, $maxBytes, $userAgent, $headers, $rejectOversize, $method, $body);
	}

	/**
	 * @param   array<string, mixed>  $options
	 *
	 * @return list<string>
	 */
	private function headerLines(array $options, string $method = 'GET', ?string $body = NULL): array {
		$out = [];
		$hasContentType = false;

		foreach((array) ($options['http_headers'] ?? []) as $line) {
			$line = str_replace(["\r", "\n"], '', trim((string) $line));

			if($line === '') {
				continue;
			}

			if(stripos($line, 'Content-Type:') === 0) {
				$hasContentType = true;
			}

			$out[] = $line;
		}

		// POST без Content-Type: JSON-тело → application/json, иначе form-urlencoded.
		if($method === 'POST' && $body !== NULL && $body !== '' && !$hasContentType) {
			$trim = ltrim($body);
			$isJson = $trim !== '' && ($trim[0] === '{' || $trim[0] === '[');
			$out[] = $isJson
				? 'Content-Type: application/json'
				: 'Content-Type: application/x-www-form-urlencoded';
		}

		return $out;
	}

	/**
	 * @param   list<string>  $headers
	 */
	private function downloadCurl(
		string $url,
		int $timeout,
		int $maxBytes,
		string $userAgent,
		array $headers = [],
		bool $rejectOversize = false,
		string $method = 'GET',
		?string $body = NULL,
	): string {
		$ch = curl_init($url);

		if($ch === false) {
			throw new \RuntimeException(__('Не удалось инициализировать curl'));
		}

		$buffer = '';

		$opts = [
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS      => 3,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
			CURLOPT_USERAGENT      => $userAgent,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_WRITEFUNCTION  => static function($handle, string $chunk) use (&$buffer, $maxBytes): int {
				$len = strlen($chunk);

				if(strlen($buffer) + $len > $maxBytes) {
					$allowed = $maxBytes - strlen($buffer);

					if($allowed > 0) {
						$buffer .= substr($chunk, 0, $allowed);
					}

					return $len;
				}

				$buffer .= $chunk;

				return $len;
			},
		];

		if($method === 'POST') {
			$opts[CURLOPT_POSTFIELDS] = $body ?? '';
		}

		curl_setopt_array($ch, $opts);

		$ok = curl_exec($ch);
		$err = curl_error($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$downloaded = (int) curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
		curl_close($ch);

		if($ok === false) {
			throw new \RuntimeException($err !== ''? $err : __('Ошибка HTTP-запроса'));
		}

		if($code >= 400) {
			throw new \RuntimeException($this->httpFailure($code, $buffer), $code);
		}

		if($rejectOversize && $downloaded > strlen($buffer)) {
			throw new \RuntimeException(__('Файл больше допустимого размера'));
		}

		return $buffer;
	}

	/**
	 * @param   list<string>  $headers
	 */
	private function downloadStream(
		string $url,
		int $timeout,
		int $maxBytes,
		string $userAgent,
		array $headers = [],
		bool $rejectOversize = false,
		string $method = 'GET',
		?string $body = NULL,
	): string {
		$http = [
			'method'        => $method,
			'timeout'       => $timeout,
			'user_agent'    => $userAgent,
			'ignore_errors' => true,
		];

		if($headers !== []) {
			$http['header'] = implode("\r\n", $headers) . "\r\n";
		}

		if($method === 'POST') {
			$http['content'] = $body ?? '';
		}

		$context = stream_context_create([
			'http' => $http,
			'ssl' => [
				'verify_peer'      => true,
				'verify_peer_name' => true,
			],
		]);

		$handle = @fopen($url, 'rb', false, $context);

		if($handle === false) {
			throw new \RuntimeException(__('Не удалось открыть URL'));
		}

		$buffer = '';

		while(!feof($handle)) {
			$chunk = fread($handle, 8192);

			if($chunk === false) {
				break;
			}

			$buffer .= $chunk;

			if(strlen($buffer) > $maxBytes) {
				if($rejectOversize) {
					fclose($handle);
					throw new \RuntimeException(__('Файл больше допустимого размера'));
				}

				$buffer = substr($buffer, 0, $maxBytes);
				break;
			}
		}

		fclose($handle);

		$code = $this->streamStatusCode();

		if($code >= 400) {
			throw new \RuntimeException($this->httpFailure($code, $buffer), $code);
		}

		return $buffer;
	}

	private function streamStatusCode(): int {
		$headers = function_exists('http_get_last_response_headers')? http_get_last_response_headers() : NULL;

		if(!isset($headers[0]) || !preg_match('/\s(\d{3})\s/', (string) $headers[0], $match)) {
			return 0;
		}

		return (int) $match[1];
	}

	private function httpFailure(int $code, string $body): string {
		$detail = $this->responseDetail($body);
		$message = __('Сервер ответил ошибкой. Код: ') . $code;

		return $detail !== ''? $message . '. ' . $detail : $message;
	}

	private function responseDetail(string $body): string {
		$trim = trim($body);

		if($trim === '') {
			return '';
		}

		$json = json_decode($trim, true);

		if(is_array($json)) {
			foreach(['message', 'error', 'error_description', 'detail'] as $key) {
				$value = $json[$key] ?? NULL;

				if(is_string($value) && trim($value) !== '') {
					return $this->clip(trim($value));
				}

				if(is_array($value)) {
					$nested = $value['message'] ?? $value['error'] ?? '';

					if(is_string($nested) && trim($nested) !== '') {
						return $this->clip(trim($nested));
					}
				}
			}
		}

		$plain = trim(html_entity_decode(strip_tags($trim), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		$plain = preg_replace('/\s+/u', ' ', $plain);

		return $this->clip(trim((string) $plain));
	}

	private function clip(string $text): string {
		if($text === '' || mb_strlen($text) <= 300) {
			return $text;
		}

		return mb_substr($text, 0, 300) . '…';
	}

	private function detectFormat(string $body): string {
		$trim = ltrim($body);

		if($trim === '') {
			return 'unknown';
		}

		if($trim[0] === '{' || $trim[0] === '[') {
			json_decode($trim, true);

			return json_last_error() === JSON_ERROR_NONE? 'json' : 'unknown';
		}

		if(str_starts_with($trim, '<')) {
			if(stripos($trim, '<feed') !== false) {
				return 'atom';
			}

			if(stripos($trim, '<rss') !== false) {
				return 'rss';
			}

			return 'xml';
		}

		return 'unknown';
	}

}
