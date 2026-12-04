<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Services\UserAgent\UserAgentConfigHelper;
use DevCraft\Modules\ParserKit\Services\UserAgent\UserAgentGeneratorFactory;
use DevCraft\Modules\ParserKit\Services\UserAgent\UserAgentPoolService;

/**
 * Выбор User-Agent для HTTP-запроса к донору.
 */
final class DonorUserAgent {

	public const MODES = ['fixed', 'pool', 'fresh'];

	/**
	 * Выбирает строку User-Agent для донора по режиму и пулу.
	 *
	 * @param   Donor   $donor   Параметр метода.
	 * @param   ?array  $config  Ассоциативный массив или список.
	 *
	 * @return string Строковый результат.
	 */
	public function resolve(Donor $donor, ?array $config = NULL): string {
		$config ??= $this->moduleConfig();
		$mode = (string) ($donor->user_agent_mode ?? 'fixed');

		if(!in_array($mode, self::MODES, true)) {
			$mode = 'fixed';
		}

		return match ($mode) {
			'pool'  => $this->fromPool($config),
			'fresh' => $this->fresh($config),
			default => $this->fixed($donor, $config),
		};
	}

	/**
	 * Фиксированный User-Agent донора или настроек.
	 *
	 * @param   Donor  $donor  Донор.
	 * @param   array  $config  Конфиг модуля или провайдера.
	 *
	 * @return string
	 */
	private function fixed(Donor $donor, array $config): string {
		$custom = trim((string) ($donor->user_agent_custom ?? ''));

		if($custom !== '') {
			return $custom;
		}

		$fallback = trim((string) ($config['http_user_agent'] ?? ''));

		return $fallback !== ''? $fallback : 'DLE-ParserKit/210.1.1';
	}

	/**
	 * User-Agent из пула.
	 *
	 * @param   array  $config  Конфиг модуля или провайдера.
	 *
	 * @return string
	 */
	private function fromPool(array $config): string {
		$picked = (new UserAgentPoolService())->pickRandomString();

		if($picked !== NULL && $picked !== '') {
			return $picked;
		}

		$fallback = trim((string) ($config['http_user_agent'] ?? ''));

		return $fallback !== ''? $fallback : 'DLE-ParserKit/210.1.1';
	}

	/**
	 * Свежий User-Agent с API генерации.
	 *
	 * @param   array  $config  Конфиг модуля или провайдера.
	 *
	 * @return string
	 */
	private function fresh(array $config): string {
		$factory = new UserAgentGeneratorFactory();

		if(!$factory->canGenerate($config)) {
			throw new \RuntimeException(__('Не задан ключ API для генерации User-Agent'));
		}

		$ua = $factory->make($config)->generate($config);

		return UserAgentConfigHelper::applyDefaultSuffix($ua, $config);
	}

	/**
	 * Конфигурация модуля ParserKit из DataManager.
	 *
	 * @return array
	 */
	private function moduleConfig(): array {
		$config = DataManager::getConfig(ParserKitIdentity::code());

		return is_array($config)? $config : [];
	}

}
