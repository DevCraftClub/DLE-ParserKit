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
	 * @param   array<string, mixed>  $options
	 */
	private function download(string $url, int $timeout, int $maxBytes, string $userAgent, array $options): string {
		$headers = $this->headerLines($options);

		if(function_exists('curl_init')) {
			return $this->downloadCurl($url, $timeout, $maxBytes, $userAgent, $headers);
		}

		return $this->downloadStream($url, $timeout, $maxBytes, $userAgent, $headers);
	}

	/**
	 * @param   array<string, mixed>  $options
	 *
	 * @return list<string>
	 */
	private function headerLines(array $options): array {
		$out = [];

		foreach((array) ($options['http_headers'] ?? []) as $line) {
			$line = str_replace(["\r", "\n"], '', trim((string) $line));

			if($line !== '') {
				$out[] = $line;
			}
		}

		return $out;
	}

	/**
	 * @param   list<string>  $headers
	 */
	private function downloadCurl(string $url, int $timeout, int $maxBytes, string $userAgent, array $headers = []): string {
		$ch = curl_init($url);

		if($ch === false) {
			throw new \RuntimeException(__('Не удалось инициализировать curl'));
		}

		$buffer = '';

		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS      => 3,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
			CURLOPT_USERAGENT      => $userAgent,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_SSL_VERIFYPEER => true,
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
		]);

		$ok = curl_exec($ch);
		$err = curl_error($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		if($ok === false) {
			throw new \RuntimeException($err !== ''? $err : __('Ошибка HTTP-запроса'));
		}

		if($code >= 400) {
			throw new \RuntimeException(__('HTTP-код ответа: ') . $code);
		}

		return $buffer;
	}

	/**
	 * @param   list<string>  $headers
	 */
	private function downloadStream(string $url, int $timeout, int $maxBytes, string $userAgent, array $headers = []): string {
		$http = [
			'method'        => 'GET',
			'timeout'       => $timeout,
			'user_agent'    => $userAgent,
			'ignore_errors' => true,
		];

		if($headers !== []) {
			$http['header'] = implode("\r\n", $headers) . "\r\n";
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

			if(strlen($buffer) >= $maxBytes) {
				$buffer = substr($buffer, 0, $maxBytes);
				break;
			}
		}

		fclose($handle);

		return $buffer;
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
