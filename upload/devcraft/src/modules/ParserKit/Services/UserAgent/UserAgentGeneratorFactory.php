<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\UserAgent;

/**
 * Выбор генератора User-Agent по настройкам модуля.
 */
final class UserAgentGeneratorFactory {

	/**
	 * Создаёт генератор User-Agent по настройкам модуля.
	 *
	 * @param   array  $config  Ассоциативный массив или список.
	 *
	 * @return UserAgentGeneratorInterface Значение типа UserAgentGeneratorInterface.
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
	 * @param   array  $config  Массив параметров.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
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
	 * @param   array  $config  Массив параметров.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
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
	 * Код источника UA для провайдера.
	 *
	 * @param   array  $config  Конфиг модуля или провайдера.
	 *
	 * @return string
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
	 * В конфиге задан ключ выбранного провайдера UA.
	 *
	 * @param   array   $config  Конфиг модуля или провайдера.
	 * @param   string  $provider
	 *
	 * @return bool
	 */
	private function providerHasKey(array $config, string $provider): bool {
		if ($provider === 'apilayer') {
			return trim((string) ($config['ua_api_key_apilayer'] ?? '')) !== '';
		}

		return trim((string) ($config['ua_api_key_ninjas'] ?? '')) !== '';
	}

}
