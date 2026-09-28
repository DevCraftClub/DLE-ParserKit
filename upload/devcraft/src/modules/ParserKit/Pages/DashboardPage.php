<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Pages;

use DevCraft\Core\Application;
use DevCraft\Core\Abstracts\AbstractPage;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\ParserKitIdentity;

/**
 * Главная страница ParserKit.
 */
final class DashboardPage extends AbstractPage {

	public function handle(): array {
		$this->addBreadcrumb(__('ParserKit'));

		$db = Application::instance()->database();
		$donors = $db->repository(Donor::class)->select()->count();
		$templates = $db->repository(FillTemplate::class)->select()->count();
		$broken = $db->repository(FillTemplate::class)->select()->where('has_broken_tags', true)->count();
		$mod = ParserKitIdentity::mod();

		return [
			'view' => 'parserkit/dashboard.twig',
			'data' => [
				'page_title' => __('ParserKit'),
				'stats'      => [
					'donors'          => $donors,
					'templates'       => $templates,
					'broken_templates'=> $broken,
				],
				'links' => [
					'donors'    => '?mod=' . $mod . '&action=donors',
					'templates' => '?mod=' . $mod . '&action=templates',
					'settings'  => '?mod=' . $mod . '&action=settings',
				],
			],
		];
	}

}
