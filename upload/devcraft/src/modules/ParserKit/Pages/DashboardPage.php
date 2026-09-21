<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Pages;

use DevCraft\Core\Abstracts\AbstractPage;

/**
 * Заглушка главной страницы модуля (каркас до реализации парсера).
 */
final class DashboardPage extends AbstractPage {

	public function handle(): array {
		$this->addBreadcrumb(__('ParserKit'));

		return [
			'view' => 'parserkit/dashboard.twig',
			'data' => [
				'page_title' => __('ParserKit'),
				'message'    => __('Каркас модуля. Спецификация: specs/001-parserkit.'),
			],
		];
	}

}
