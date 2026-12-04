<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\UserAgent;

use DevCraft\Modules\ParserKit\Services\UserAgent\Dto\UserAgentParseResult;
use donatj\UserAgent\UserAgentParser;

/**
 * Локальный разбор User-Agent без сети и без ключа API.
 * Пакет: `donatj/phpuseragentparser` через composerRequired в манифесте.
 */
final class LocalUserAgentParser {

	/**
	 * Разбор токена Twig.
	 *
	 * @param   string  $ua  Строка User-Agent.
	 *
	 * @return UserAgentParseResult Значение типа UserAgentParseResult.
	 */
	public function parse(string $ua): UserAgentParseResult {
		$raw = trim($ua);

		if ($raw === '') {
			return new UserAgentParseResult(
				raw           : '',
				valid         : FALSE,
				invalid_reason: __('Пустая строка'),
			);
		}

		if (!class_exists(UserAgentParser::class)) {
			return new UserAgentParseResult(
				raw           : $raw,
				valid         : FALSE,
				invalid_reason: __('Не установлен пакет donatj/phpuseragentparser. Установите зависимости Composer в админке DevCraft.'),
			);
		}

		try {
			$parsed   = (new UserAgentParser())->parse($raw);
			$browser  = trim((string) $parsed->browser());
			$version  = trim((string) $parsed->browserVersion());
			$platform = trim((string) $parsed->platform());

			if ($browser === '' && $platform === '') {
				return new UserAgentParseResult(
					raw           : $raw,
					valid         : FALSE,
					invalid_reason: __('Не удалось разобрать строку'),
				);
			}

			return new UserAgentParseResult(
				raw            : $raw,
				valid          : TRUE,
				browser        : $browser,
				browser_version: $version,
				os             : $platform,
				device         : $platform,
				device_type    : $this->guessDeviceType($platform, $raw),
			);
		} catch (\Throwable $e) {
			return new UserAgentParseResult(
				raw           : $raw,
				valid         : FALSE,
				invalid_reason: $e->getMessage() !== '' ? $e->getMessage() : __('Ошибка разбора'),
			);
		}
	}

	/**
	 * Угадывает тип устройства по строке User-Agent.
	 *
	 * @param   string  $platform  Строковое значение.
	 * @param   string  $raw       Строковое значение.
	 *
	 * @return string Строковый результат.
	 */
	private function guessDeviceType(string $platform, string $raw): string {
		$hay = strtolower($platform . ' ' . $raw);

		if (str_contains($hay, 'ipad') || str_contains($hay, 'tablet')) {
			return 'tablet';
		}

		if (
			str_contains($hay, 'android')
			|| str_contains($hay, 'iphone')
			|| str_contains($hay, 'mobile')
			|| str_contains($hay, 'ipod')
		) {
			return 'mobile';
		}

		return 'computer';
	}

}
