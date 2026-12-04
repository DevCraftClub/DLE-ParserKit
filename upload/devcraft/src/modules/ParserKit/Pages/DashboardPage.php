<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Pages;

use DevCraft\Core\Abstracts\AbstractPage;
use DevCraft\Core\Application;
use DevCraft\Modules\Admin\Services\DashboardPackageMetricService;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\ParserKitIdentity;

/**
 * Главная страница ParserKit по общей панели модуля, со сводкой счётчиков.
 */
final class DashboardPage extends AbstractPage {

	/**
	 * Точка входа: разбор запроса и ответ.
	 *
	 * @return array Массив результата.
	 */
	public function handle(): array {
		$registry  = Application::instance()->registry();
		$plugin    = $registry->forMod(ParserKitIdentity::mod());
		$meta      = $plugin?->meta() ?? [];
		$context   = $this->adminContext();
		$changelog = $plugin?->changelog() ?? [];
		$latest    = isset($changelog[0]) ? $changelog[0]->toArray() : NULL;
		$mod       = $plugin?->mod() ?? ParserKitIdentity::mod();
		$appCode   = (string) ($meta['module_code'] ?? ParserKitIdentity::code());
		$metrics   = new DashboardPackageMetricService();
		$menu      = [];

		if ($latest !== NULL) {
			$latest['teaser_items'] = $changelog[0]->teaserItems(3);
		}

		foreach ($context->menu() as $link) {
			if ($link->type !== 'link' || $link->action === NULL || $link->action === 'dashboard') {
				continue;
			}

			$menu[] = [
				'name'   => $link->name,
				'link'   => $link->link,
				'icon'   => $link->extra,
				'action' => $link->action,
			];
		}

		$db        = Application::instance()->database();
		$donors    = $db->repository(Donor::class)->select()->count();
		$templates = $db->repository(FillTemplate::class)->select()->count();
		$broken    = $db->repository(FillTemplate::class)->select()->where('has_broken_tags', TRUE)->count();

		$composerPackages = $metrics->packagesForDashboard($appCode);
		$composer         = $composerPackages !== []
			? [
				'url'              => '?mod=devcraft&action=composer&' . http_build_query([
						'filter_rules' => [
							[
								'field' => 'app_code',
								'type'  => 'multi',
								'value' => [$appCode],
							],
						],
					]),
				'missing_required' => $metrics->missingRequiredCount($appCode),
				'packages'         => $composerPackages,
			]
			: NULL;

		return [
			'view' => 'pages/dashboard.twig',
			'data' => [
				'page_title' => (string) ($meta['name'] ?? 'ParserKit'),
				'dashboard'  => [
					'app'              => [
						'name'        => (string) ($meta['name'] ?? 'ParserKit'),
						'version'     => (string) ($meta['version'] ?? '0.0.0'),
						'description' => (string) ($meta['description'] ?? ''),
						'icon'        => (string) ($meta['icon'] ?? ''),
						'docsLink'    => (string) ($meta['docsLink'] ?? ''),
						'siteLink'    => (string) ($meta['siteLink'] ?? ''),
						'siteId'      => (int) ($meta['siteId'] ?? 0),
						'code'        => $appCode,
					],
					'author'           => $context->author()->toArray(),
					'lic_link'         => $context->licLink(),
					'menu'             => $menu,
					'changelog_latest' => $latest,
					'changelog_url'    => '?mod=' . $mod . '&action=changelog',
					'show_assets'      => FALSE,
					'show_update'      => FALSE,
					'composer'         => $composer,
					'stats_title'      => __('Сводка'),
					'stats'            => [
						[
							'key'   => 'donors',
							'label' => __('Доноры'),
							'value' => $donors,
							'icon'  => 'mif-feed',
							'url'   => '?mod=' . $mod . '&action=donors',
						],
						[
							'key'   => 'templates',
							'label' => __('Шаблоны'),
							'value' => $templates,
							'icon'  => 'mif-files-empty',
							'url'   => '?mod=' . $mod . '&action=templates',
						],
						[
							'key'   => 'broken_templates',
							'label' => __('Сломанные теги'),
							'value' => $broken,
							'icon'  => 'mif-warning',
							'url'   => '?mod=' . $mod . '&action=templates',
						],
					],
				],
			],
		];
	}

}
