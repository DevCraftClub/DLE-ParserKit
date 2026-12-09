<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Proxy;

use DevCraft\Modules\ParserKit\Models\Proxy;
use RuntimeException;

/**
 * CURLOPT_* для выбранного прокси.
 */
final class ProxyCurlOptions {

	/**
	 * Собирает опции curl из режима common/proxy.
	 *
	 * @param   array{mode?:string,fixed_id?:int|null}  $proxy
	 *
	 * @return array<int, mixed>
	 *
	 * @throws RuntimeException Пустой пул при mode=pool или нет fixed.
	 */
	public function forMode(array $proxy): array {
		$mode = (string) ($proxy['mode'] ?? 'off');

		if ($mode === 'off' || $mode === '') {
			return [];
		}

		$pool = new ProxyPoolService();

		if ($mode === 'fixed') {
			$id = (int) ($proxy['fixed_id'] ?? 0);

			if ($id <= 0) {
				throw new RuntimeException('Выберите прокси в общих настройках донора');
			}

			$row = $pool->findOne($id);

			if ($row === NULL || !$row->active) {
				throw new RuntimeException('Выбранный прокси не найден или выключен');
			}

			return $this->forProxy($row);
		}

		if ($mode === 'pool') {
			return $this->forProxy($pool->pickNext());
		}

		return [];
	}

	/**
	 * @return array<int, mixed>
	 */
	public function forProxy(Proxy $row): array {
		$opts = [
			CURLOPT_PROXY     => $row->host . ':' . $row->port,
			CURLOPT_PROXYTYPE => $this->curlType($row->type),
		];

		if ($row->username !== NULL && $row->username !== '') {
			$auth = $row->username;

			if ($row->password !== NULL && $row->password !== '') {
				$auth .= ':' . $row->password;
			}

			$opts[CURLOPT_PROXYUSERPWD] = $auth;
		}

		return $opts;
	}

	private function curlType(string $type): int {
		return match ($type) {
			'https'   => defined('CURLPROXY_HTTPS') ? CURLPROXY_HTTPS : CURLPROXY_HTTP,
			'socks4'  => CURLPROXY_SOCKS4,
			'socks4a' => defined('CURLPROXY_SOCKS4A') ? CURLPROXY_SOCKS4A : CURLPROXY_SOCKS4,
			'socks5'  => CURLPROXY_SOCKS5,
			default   => CURLPROXY_HTTP,
		};
	}

}
