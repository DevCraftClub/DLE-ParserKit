<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Cache\CacheControl;
use Throwable;

/**
 * Краткий кэш ответа донора и лимит запросов на хост.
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

	/** @var array<string, int> Запасной счётчик, если пул кэша недоступен. */
	private static array $memoryHostCounts = [];

	/**
	 * Читает значение из кэша по ключу или возвращает null.
	 *
	 * @param   string  $key  Ключ настройки или кэша.
	 *
	 * @return ?array Значение типа array или null.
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
	 * Пишет значение в кэш / хранилище.
	 *
	 * @param   string  $key      Ключ настройки или кэша.
	 * @param   array   $payload  Массив параметров.
	 *
	 * @return void Ничего не возвращает.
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
	 *
	 * @param   string  $host  Строковое значение.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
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
			$key = $name;

			$count = self::$memoryHostCounts[$key] ?? 0;

			if ($count >= self::HOST_LIMIT) {
				return false;
			}

			self::$memoryHostCounts[$key] = $count + 1;

			return true;
		}
	}

	/**
	 * Строит ключ элемента кэша загрузки.
	 *
	 * @param   string  $kind  Строковое значение.
	 * @param   string  $name  Имя записи.
	 *
	 * @return string Строковый результат.
	 */
	private static function itemKey(string $kind, string $name): string {
		$safe = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $kind . '_' . $name) ?? ($kind . '_' . $name);

		return 'parserkit/' . $safe;
	}

}
