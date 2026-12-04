<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Pages;

use DevCraft\Core\Abstracts\AbstractPage;
use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Services\UserAgent\UserAgentPoolService;

/**
 * Пул User-Agent: просмотр, генерация, ротация.
 */
final class UserAgentsPage extends AbstractPage {

	/**
	 * Точка входа: разбор запроса и ответ.
	 *
	 * @return array Массив результата.
	 */
	public function handle(): array {
		$this->addBreadcrumb(__('User-Agents'));

		$config  = DataManager::getConfig(ParserKitIdentity::code());
		$config  = is_array($config) ? $config : [];
		$pool    = new UserAgentPoolService();
		$mod     = ParserKitIdentity::mod();
		$token   = trim((string) ($config['ua_cron_token'] ?? ''));
		$cronUrl = '';

		if ($token !== '') {
			// Секрет не в query: передавайте POST token или заголовок X-ParserKit-Cron.
			$cronUrl = '/devcraft/ajax.php?' . http_build_query([
					'controller' => 'public',
					'mod'        => $mod,
					'method'     => 'ua_rotate',
				]);
		}

		return [
			'view' => 'parserkit/user_agents.twig',
			'data' => [
				'page_title'             => __('User-Agents'),
				'items'                  => $pool->listRows(),
				'pool_count'             => $pool->count(),
				'ua_rotate_batch'        => max(1, (int) ($config['ua_rotate_batch'] ?? 20)),
				'ua_rotate_last_at'      => (string) ($config['ua_rotate_last_at'] ?? ''),
				'ua_rotate_last_message' => (string) ($config['ua_rotate_last_message'] ?? ''),
				'cron_url'               => $cronUrl,
				'cron_token_set'         => $token !== '',
				'settings_url'           => '?mod=' . $mod . '&action=settings',
			],
		];
	}

}
