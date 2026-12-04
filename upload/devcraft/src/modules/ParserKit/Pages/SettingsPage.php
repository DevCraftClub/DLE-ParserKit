<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Pages;

use DevCraft\Core\Abstracts\AbstractPage;
use DevCraft\Core\Interfaces\SettingsPageInterface;
use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\ParserKitIdentity;

/**
 * Настройки ParserKit.
 */
final class SettingsPage extends AbstractPage implements SettingsPageInterface {

	/**
	 * Точка входа: разбор запроса и ответ.
	 *
	 * @return array Массив результата.
	 */
	public function handle(): array {
		$this->addBreadcrumb(__('Настройки'));

		$config  = DataManager::getConfig(ParserKitIdentity::code());
		$config  = is_array($config) ? $config : [];
		$mod     = ParserKitIdentity::mod();
		$token   = trim((string) ($config['ua_cron_token'] ?? ''));
		$cronUrl = '';

		if ($token !== '') {
			$cronUrl = '/devcraft/ajax.php?' . http_build_query([
					'controller' => 'public',
					'mod'        => $mod,
					'method'     => 'ua_rotate',
				]);
		}

		return [
			'view' => 'parserkit/settings.twig',
			'data' => [
				'page_title'             => __('Настройки'),
				'ua_cron_url'            => $cronUrl,
				'ua_rotate_last_at'      => (string) ($config['ua_rotate_last_at'] ?? ''),
				'ua_rotate_last_message' => (string) ($config['ua_rotate_last_message'] ?? ''),
				'user_agents_url'        => '?mod=' . $mod . '&action=user_agents',
			],
		];
	}

	/**
	 * Доп. данные для формы настроек.
	 *
	 * @return array Массив результата.
	 */
	public function supplementFormData(): array {
		return [];
	}

}
