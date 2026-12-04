<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Pages;

use DevCraft\Core\Application;
use DevCraft\Core\Abstracts\AbstractPage;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\RequestSchema;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;

/**
 * Список доноров.
 */
final class DonorsPage extends AbstractPage {

	/**
	 * Точка входа: разбор запроса и ответ.
	 *
	 * @return array Массив результата.
	 */
	public function handle(): array {
		$this->addBreadcrumb(__('Доноры'));

		/** @var DonorRepository $repo */
		$repo = Application::instance()->database()->repository(Donor::class);
		$mod  = ParserKitIdentity::mod();
		$rows = [];

		foreach ($repo->findAllOrdered() as $item) {
			$rows[] = [
				'id'                => $item->id(),
				'name'              => $item->name,
				'url'               => $item->url,
				'last_probe_status' => $item->schemaByPrefix(RequestSchema::PREFIX_QUERY)?->last_probe_status ?? 'never',
				'active'            => $item->active,
				'fields_count'      => count(array_filter(
					$item->getSchemaFields(),
					static fn (array $f): bool => !empty($f['present']),
				)),
				'edit_url'          => '?mod=' . $mod . '&action=edit_donor&id=' . $item->id(),
			];
		}

		return [
			'view' => 'parserkit/donors.twig',
			'data' => [
				'page_title' => __('Доноры'),
				'items'      => $rows,
				'new_url'    => '?mod=' . $mod . '&action=edit_donor',
			],
		];
	}

}
