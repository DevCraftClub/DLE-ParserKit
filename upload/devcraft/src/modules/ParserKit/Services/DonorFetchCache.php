<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Cache\CacheControl;
use Throwable;

/**
 * Краткий кэш ответа донора и лимит запросов на хост (P11).
 *
 * @package    DevCraft\Modules\ParserKit
 * @since      210.1.1
 * @subpackage Services
 */
final class DonorFetchCache {

	private const string TYPE = 'parserkit_donor';

	/** Секунды хранения успешного ответа. */
	private const int TTL_SEC = 180;

	/** Запросов на хост за окно. */
	private const int HOST_LIMIT = 30;

	private const int HOST_WINDOW_SEC = 60;

	/**
	 * @return array{probe:array<string,mixed>,request:array<string,mixed>}|null
	 */
	public static function get(string $key): ?array {
		try {
			$item = CacheControl::pool()->getItem(self::itemKey('body', $key));

			if (!$item->isHit()) {
				return null;
			}

			$data = $item->get();

			return is_array($data) ? $data : null;
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * @param   array{probe:array<string,mixed>,request:array<string,mixed>}  $payload
	 */
	public static function put(string $key, array $payload): void {
		try {
			$pool = CacheControl::pool();
			$item = $pool->getItem(self::itemKey('body', $key));
			$item->set($payload);
			$item->expiresAfter(self::TTL_SEC);
			$pool->save($item);
		} catch (Throwable) {
			// кэш не обязателен
		}
	}

	/**
	 * Простой счётчик: не больше HOST_LIMIT запросов к хосту за минуту.
	 */
	public static function allowHost(string $host): bool {
		$host = strtolower(trim($host));

		if ($host === '') {
			return true;
		}

		$bucket = (string) intdiv(time(), self::HOST_WINDOW_SEC);
		$name   = 'host_' . hash('sha256', $host . '|' . $bucket);

		try {
			$pool = CacheControl::pool();
			$item = $pool->getItem(self::itemKey('rl', $name));
			$count = $item->isHit() ? (int) $item->get() : 0;

			if ($count >= self::HOST_LIMIT) {
				return false;
			}

			$item->set($count + 1);
			$item->expiresAfter(self::HOST_WINDOW_SEC + 5);
			$pool->save($item);

			return true;
		} catch (Throwable) {
			return true;
		}
	}

	private static function itemKey(string $kind, string $name): string {
		$safe = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $kind . '_' . $name) ?? ($kind . '_' . $name);

		return 'parserkit/' . $safe;
	}

}
