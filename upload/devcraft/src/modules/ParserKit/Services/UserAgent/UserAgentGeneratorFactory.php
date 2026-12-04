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
		$provider = $this->resolveGenerateProvider($config);

		if ($provider === NULL) {
			throw new \RuntimeException(__('Локальный режим не генерирует строки через API'));
		}

		return match ($provider) {
			'apilayer' => new ApiLayerUserAgentGenerator(),
			default    => new ApiNinjasUserAgentGenerator(),
		};
	}

	/**
	 * Есть ли ключ у выбранного сервиса (без запасного).
	 *
	 * @param   array<string, mixed>  $config
	 */
	public function hasKey(array $config): bool {
		$provider = (string) ($config['ua_provider'] ?? 'api_ninjas');

		if ($provider === 'local') {
			return FALSE;
		}

		return $this->providerHasKey($config, $provider);
	}

	/**
	 * Можно ли сгенерировать строку через любой настроенный API-ключ.
	 *
	 * @param   array<string, mixed>  $config
	 */
	public function canGenerate(array $config): bool {
		return $this->resolveGenerateProvider($config) !== NULL;
	}

	/**
	 * Сервис для разовой генерации: выбранный, иначе первый с ключом.
	 *
	 * @param   array<string, mixed>  $config
	 *
	 * @return  'api_ninjas'|'apilayer'|null
	 */
	public function resolveGenerateProvider(array $config): ?string {
		$provider = (string) ($config['ua_provider'] ?? 'api_ninjas');

		if ($provider !== 'local' && $this->providerHasKey($config, $provider)) {
			return $provider === 'apilayer' ? 'apilayer' : 'api_ninjas';
		}

		if ($this->providerHasKey($config, 'api_ninjas')) {
			return 'api_ninjas';
		}

		if ($this->providerHasKey($config, 'apilayer')) {
			return 'apilayer';
		}

		return NULL;
	}

	/**
	 * @param   array<string, mixed>  $config
	 */
	public function providerToUaSource(array $config): string {
		$provider = $this->resolveGenerateProvider($config) ?? (string) ($config['ua_provider'] ?? 'api_ninjas');

		return match ($provider) {
			'apilayer' => 'apilayer',
			'local'    => 'local',
			default    => 'apininja',
		};
	}

	/**
	 * @param   array<string, mixed>  $config
	 */
	private function providerHasKey(array $config, string $provider): bool {
		if ($provider === 'apilayer') {
			return trim((string) ($config['ua_api_key_apilayer'] ?? '')) !== '';
		}

		return trim((string) ($config['ua_api_key_ninjas'] ?? '')) !== '';
	}

}
