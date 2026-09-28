<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\UserAgent;

/**
 * Генерация User-Agent через внешний API.
 */
interface UserAgentGeneratorInterface {

	/**
	 * @param   array<string, mixed>  $config     Конфиг модуля ParserKit
	 * @param   array<string, mixed>  $overrides  Переопределения фильтров (os/browser/device и т.п.)
	 *
	 * @throws \RuntimeException
	 */
	public function generate(array $config, array $overrides = []): string;

}
