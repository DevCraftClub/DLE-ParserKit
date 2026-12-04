<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\UserAgent;

/**
 * APILayer User Agent API: GET /user_agent/generate
 */
final class ApiLayerUserAgentGenerator implements UserAgentGeneratorInterface {

	/**
	 * Запрашивает у внешнего API новую строку User-Agent.
	 *
	 * @param   array  $config     Ассоциативный массив или список.
	 * @param   array  $overrides  Ассоциативный массив или список.
	 *
	 * @return string Строковый результат.
	 */
	public function generate(array $config, array $overrides = []): string {
		$key = trim((string) ($config['ua_api_key_apilayer'] ?? ''));

		if ($key === '') {
			throw new \RuntimeException(__('Не задан ключ APILayer'));
		}

		$query = UserAgentConfigHelper::apilayerQuery($config, $overrides);

		$url = 'https://api.apilayer.com/user_agent/generate';

		if ($query !== []) {
			$url .= '?' . http_build_query($query);
		}

		[$code, $body] = $this->get($url, ['apikey: ' . $key]);

		if ($code < 200 || $code >= 300) {
			throw new \RuntimeException(__('APILayer ответил ошибкой. Код: ') . $code);
		}

		$json = json_decode($body, TRUE);

		if (!is_array($json)) {
			throw new \RuntimeException(__('APILayer вернул непонятный ответ'));
		}

		$ua = trim((string) ($json['ua'] ?? ''));

		if ($ua === '') {
			throw new \RuntimeException(__('APILayer не вернул User-Agent'));
		}

		return $ua;
	}

	/**
	 * Запрашивает строку User-Agent у сервиса APILayer.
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
				throw new \RuntimeException($err !== '' ? $err : __('Ошибка запроса к APILayer'));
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
			throw new \RuntimeException(__('Ошибка запроса к APILayer'));
		}

		$code            = 0;
		$responseHeaders = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : NULL;

		if (isset($responseHeaders[0]) && preg_match('/\s(\d{3})\s/', (string) $responseHeaders[0], $m)) {
			$code = (int) $m[1];
		}

		return [$code, $raw];
	}

}
