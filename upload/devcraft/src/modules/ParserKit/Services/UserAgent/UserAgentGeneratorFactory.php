<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\UserAgent;

/**
 * Выбор генератора User-Agent по настройкам модуля.
 */
final class UserAgentGeneratorFactory {

	/**
	 * @param   array<string, mixed>  $config
	 */
	public function make(array $config): UserAgentGeneratorInterface {
		$provider = (string) ($config['ua_provider'] ?? 'api_ninjas');

		return match ($provider) {
			'apilayer' => new ApiLayerUserAgentGenerator(),
			'local'    => throw new \RuntimeException(__('Локальный режим не генерирует строки через API')),
			default    => new ApiNinjasUserAgentGenerator(),
		};
	}

	/**
	 * @param   array<string, mixed>  $config
	 */
	public function hasKey(array $config): bool {
		$provider = (string) ($config['ua_provider'] ?? 'api_ninjas');

		if($provider === 'local') {
			return false;
		}

		if($provider === 'apilayer') {
			return trim((string) ($config['ua_api_key_apilayer'] ?? '')) !== '';
		}

		return trim((string) ($config['ua_api_key_ninjas'] ?? '')) !== '';
	}

	/**
	 * @param   array<string, mixed>  $config
	 */
	public function providerToUaSource(array $config): string {
		$provider = (string) ($config['ua_provider'] ?? 'api_ninjas');

		return match ($provider) {
			'apilayer' => 'apilayer',
			'local'    => 'local',
			default    => 'apininja',
		};
	}

}
