<?php

declare(strict_types=1);

if(!defined('DATALIFEENGINE')) {
	die('Hacking attempt!');
}

use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Services\UserAgent\UserAgentPoolService;

if(!function_exists('parserkitUaRunCron')) {
	/**
	 * Вызов из engine/modules/cron.php при совпадении уровня $cron с ua_dle_cron.
	 */
	function parserkitUaRunCron(): void {
		global $cron;

		if(!defined('DEVCRAFT_BOOTSTRAPPED')) {
			require_once DLEPlugins::Check(ROOT_DIR . '/devcraft/init.php');
		}

		if(!defined('DEVCRAFT_BOOTSTRAPPED')) {
			return;
		}

		$config = DataManager::getConfig(ParserKitIdentity::code());
		$config = is_array($config)? $config : [];

		if(empty($config['ua_rotate_enabled'])) {
			return;
		}

		$level = (string) ($config['ua_dle_cron'] ?? 'off');

		if($level === 'off' || $level === '') {
			return;
		}

		$cronLevel = (int) ($cron ?? 0);

		if($cronLevel < 1 || $cronLevel !== (int) $level) {
			return;
		}

		(new UserAgentPoolService())->rotate();
	}
}
