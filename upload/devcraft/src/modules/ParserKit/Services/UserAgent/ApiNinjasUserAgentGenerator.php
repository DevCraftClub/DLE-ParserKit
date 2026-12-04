<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\UserAgent;

/**
 * API Ninjas: GET /v1/useragentgenerate
 */
final class ApiNinjasUserAgentGenerator implements UserAgentGeneratorInterface {

	/**
	 * Запрашивает у внешнего API новую строку User-Agent.
	 *
	 * @param   array  $config     Ассоциативный массив или список.
	 * @param   array  $overrides  Ассоциативный массив или список.
	 *
	 * @return string Строковый результат.
	 */
	public function generate(array $config, array $overrides = []): string {
		$key = trim((string) ($config['ua_api_key_ninjas'] ?? ''));

		if ($key === '') {
			throw new \RuntimeException(__('Не задан ключ API Ninjas'));
		}

		$query = UserAgentConfigHelper::ninjasQuery($config, $overrides);

		$url = 'https://api.api-ninjas.com/v1/useragentgenerate';

		if ($query !== []) {
			$url .= '?' . http_build_query($query);
		}

		[$code, $body] = $this->get($url, ['X-Api-Key: ' . $key]);

		if ($code < 200 || $code >= 300) {
			throw new \RuntimeException(__('API Ninjas ответил ошибкой. Код: ') . $code);
		}

		$json = json_decode($body, TRUE);

		if (!is_array($json)) {
			throw new \RuntimeException(__('API Ninjas вернул непонятный ответ'));
		}

		$ua = trim((string) ($json['user_agent'] ?? ''));

		if ($ua === '') {
			throw new \RuntimeException(__('API Ninjas не вернул User-Agent'));
		}

		return $ua;
	}

	/**
	 * Запрашивает строку User-Agent у сервиса API Ninjas.
	 *
	 * @param   string  $url      URL для проверки или запроса.
	 * @param   array   $headers  Массив параметров.
	 *
	 * @return array Массив результата.
	 */
	private function get(string $url, array $headers): array {
		if (function_exists('curl_init')) {
			$ch = curl_init($url);

			if ($ch === FALSE) {
				throw new \RuntimeException(__('Не удалось инициализировать curl'));
			}

			curl_setopt_array($ch, [
				CURLOPT_RETURNTRANSFER => TRUE,
				CURLOPT_HTTPHEADER     => $headers,
				CURLOPT_TIMEOUT        => 8,
				CURLOPT_CONNECTTIMEOUT => 3,
				CURLOPT_SSL_VERIFYPEER => TRUE,
			]);
			$raw  = curl_exec($ch);
			$err  = curl_error($ch);
			$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
			curl_close($ch);

			if ($raw === FALSE) {
				throw new \RuntimeException($err !== '' ? $err : __('Ошибка запроса к API Ninjas'));
			}

			return [$code, (string) $raw];
		}

		$context = stream_context_create([
			'http' => [
				'method'        => 'GET',
				'timeout'       => 20,
				'header'        => implode("\r\n", $headers) . "\r\n",
				'ignore_errors' => TRUE,
			],
			'ssl'  => [
				'verify_peer'      => TRUE,
				'verify_peer_name' => TRUE,
			],
		]);
		$raw     = @file_get_contents($url, FALSE, $context);

		if ($raw === FALSE) {
			throw new \RuntimeException(__('Ошибка запроса к API Ninjas'));
		}

		$code            = 0;
		$responseHeaders = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : NULL;

		if (isset($responseHeaders[0]) && preg_match('/\s(\d{3})\s/', (string) $responseHeaders[0], $m)) {
			$code = (int) $m[1];
		}

		return [$code, $raw];
	}

}
