<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Pages;

use DevCraft\Core\Abstracts\AbstractPage;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Services\DonorRequestContext;
use DevCraft\Modules\ParserKit\Services\Proxy\ProxyPoolService;

/**
 * Пул прокси: ручное добавление и правка.
 */
final class ProxiesPage extends AbstractPage {

	public function handle(): array {
		$this->addBreadcrumb(__('Прокси'));

		$pool = new ProxyPoolService();
		$mod  = ParserKitIdentity::mod();

		return [
			'view' => 'parserkit/proxies.twig',
			'data' => [
				'page_title'   => __('Прокси'),
				'items'        => $pool->listRows(),
				'pool_count'   => $pool->count(),
				'proxy_types'  => DonorRequestContext::PROXY_TYPES,
				'settings_url' => '?mod=' . $mod . '&action=settings',
			],
		];
	}

}
