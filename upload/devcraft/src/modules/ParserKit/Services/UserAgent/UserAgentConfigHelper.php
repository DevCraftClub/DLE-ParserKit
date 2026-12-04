<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\UserAgent;

/**
 * Хелперы фильтров и суффикса UA по умолчанию.
 */
final class UserAgentConfigHelper {

	/**
	 * Одно случайное непустое значение из multi/строки.
	 *
	 * @param   mixed  $value  Значение для преобразования.
	 *
	 * @return string Строковый результат.
	 */
	public static function pickOne(mixed $value): string {
		if (is_array($value)) {
			$filtered = [];

			foreach ($value as $item) {
				$item = trim((string) $item);

				if ($item !== '') {
					$filtered[] = $item;
				}
			}

			if ($filtered === []) {
				return '';
			}

			return $filtered[array_rand($filtered)];
		}

		return trim((string) $value);
	}

	/**
	 * Дописывает суффикс UA из настроек, если включено.
	 *
	 * @param   string  $ua  Строка User-Agent.
	 * @param   array   $config  Конфиг модуля или провайдера.
	 *
	 * @return string
	 */
	public static function applyDefaultSuffix(string $ua, array $config): string {
		$ua = trim($ua);

		if ($ua === '' || empty($config['ua_autogen_include_default'])) {
			return $ua;
		}

		$default = trim((string) ($config['http_user_agent'] ?? ''));

		if ($default === '') {
			return $ua;
		}

		if (str_ends_with($ua, $default)) {
			return $ua;
		}

		return $ua . ' ' . $default;
	}

	/**
	 * Параметры запроса к API Ninjas.
	 *
	 * @param   array  $config  Конфиг модуля или провайдера.
	 * @param   array  $overrides  Переопределения фильтров генерации.
	 *
	 * @return array
	 */
	public static function ninjasQuery(array $config, array $overrides = []): array {
		$query = [];
		$map   = [
			'os'      => 'ua_ninjas_os',
			'browser' => 'ua_ninjas_browser',
			'brand'   => 'ua_ninjas_brand',
			'model'   => 'ua_ninjas_model',
		];

		foreach ($map as $param => $cfgKey) {
			$value = array_key_exists($param, $overrides)
				? self::pickOne($overrides[$param])
				: self::pickOne($config[$cfgKey] ?? '');

			if ($value !== '') {
				$query[$param] = $value;
			}
		}

		return $query;
	}

	/**
	 * Параметры запроса к APILayer.
	 *
	 * @param   array  $config  Конфиг модуля или провайдера.
	 * @param   array  $overrides  Переопределения фильтров генерации.
	 *
	 * @return array
	 */
	public static function apilayerQuery(array $config, array $overrides = []): array {
		$query = [];

		$devices  = self::listOrLegacy(
			$config['ua_apilayer_devices'] ?? NULL,
			$config,
			['desktop' => 'ua_apilayer_desktop', 'mobile' => 'ua_apilayer_mobile', 'tablet' => 'ua_apilayer_tablet'],
		);
		$osList   = self::listOrLegacy(
			$config['ua_apilayer_os'] ?? NULL,
			$config,
			['windows' => 'ua_apilayer_windows', 'linux' => 'ua_apilayer_linux', 'mac' => 'ua_apilayer_mac', 'android' => 'ua_apilayer_android'],
		);
		$browsers = self::listOrLegacy(
			$config['ua_apilayer_browsers'] ?? NULL,
			$config,
			['chrome' => 'ua_apilayer_chrome', 'firefox' => 'ua_apilayer_firefox', 'ie' => 'ua_apilayer_ie'],
		);

		if (array_key_exists('device', $overrides)) {
			$one = self::pickOne($overrides['device']);

			if ($one !== '') {
				$query[$one] = 'true';
			}
		} else {
			$one = self::pickOne($devices);

			if ($one !== '') {
				$query[$one] = 'true';
			}
		}

		if (array_key_exists('os', $overrides)) {
			$one = self::pickOne($overrides['os']);

			if ($one !== '') {
				$query[$one] = 'true';
			}
		} else {
			$one = self::pickOne($osList);

			if ($one !== '') {
				$query[$one] = 'true';
			}
		}

		if (array_key_exists('browser', $overrides)) {
			$one = self::pickOne($overrides['browser']);

			if ($one !== '') {
				$query[$one] = 'true';
			}
		} else {
			$one = self::pickOne($browsers);

			if ($one !== '') {
				$query[$one] = 'true';
			}
		}

		return $query;
	}

	/**
	 * Список схем или legacy-совместимый вид.
	 *
	 * @param   mixed  $multi
	 * @param   array  $config  Конфиг модуля или провайдера.
	 * @param   array  $legacyMap
	 *
	 * @return array
	 */
	private static function listOrLegacy(mixed $multi, array $config, array $legacyMap): array {
		if (is_array($multi) && $multi !== []) {
			$out = [];

			foreach ($multi as $item) {
				$item = trim((string) $item);

				if ($item !== '') {
					$out[] = $item;
				}
			}

			return $out;
		}

		$out = [];

		foreach ($legacyMap as $value => $cfgKey) {
			if (!empty($config[$cfgKey])) {
				$out[] = $value;
			}
		}

		return $out;
	}

}
