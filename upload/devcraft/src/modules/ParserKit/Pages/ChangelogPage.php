<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Pages;

use DevCraft\Core\Abstracts\AbstractPage;

/**
 * Журнал изменений ParserKit.
 */
final class ChangelogPage extends AbstractPage {

	/**
	 * Точка входа: разбор запроса и ответ.
	 *
	 * @return array Массив результата.
	 */
	public function handle(): array {
		$this->addBreadcrumb(__('Журнал изменений'));

		return [
			'view' => 'pages/changelog.twig',
			'data' => [
				'page_title' => __('Журнал изменений'),
			],
		];
	}

}
