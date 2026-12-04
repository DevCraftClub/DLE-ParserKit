<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Pages;

use DevCraft\Core\Application;
use DevCraft\Core\Abstracts\AbstractPage;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Repositories\FillTemplateRepository;

/**
 * Список шаблонов заполнения.
 */
final class TemplatesPage extends AbstractPage {

	/**
	 * Точка входа: разбор запроса и ответ.
	 *
	 * @return array Массив результата.
	 */
	public function handle(): array {
		$this->addBreadcrumb(__('Шаблоны'));

		$donorFilter = (int) ($_GET['donor_id'] ?? 0);
		$db          = Application::instance()->database();
		/** @var FillTemplateRepository $repo */
		$repo = Application::instance()->database()->repository(FillTemplate::class);
		/** @var DonorRepository $donorRepo */
		$donorRepo = $db->repository(Donor::class);
		$mod       = ParserKitIdentity::mod();

		$select = $repo->select()->orderBy('id', 'DESC');

		if ($donorFilter > 0) {
			$select = $select->where('donor_id', $donorFilter);
		}

		/** @var list<FillTemplate> $items */
		$items    = $select->fetchAll();
		$donorMap = [];

		foreach ($donorRepo->findAllOrdered() as $donor) {
			$donorMap[$donor->id()] = $donor->name;
		}

		$rows = [];

		foreach ($items as $item) {
			$rows[] = [
				'id'              => $item->id(),
				'name'            => $item->name,
				'donor_name'      => $donorMap[$item->donor_id] ?? ('#' . $item->donor_id),
				'donor_id'        => $item->donor_id,
				'has_broken_tags' => $item->has_broken_tags,
				'active'          => $item->active,
				'edit_url'        => '?mod=' . $mod . '&action=edit_template&id=' . $item->id(),
			];
		}

		return [
			'view' => 'parserkit/templates.twig',
			'data' => [
				'page_title'   => __('Шаблоны'),
				'items'        => $rows,
				'donors'       => $donorMap,
				'donor_filter' => $donorFilter,
				'new_url'      => '?mod=' . $mod . '&action=edit_template' . ($donorFilter > 0 ? '&donor_id=' . $donorFilter : ''),
			],
		];
	}

}
