<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Pages;

use DevCraft\Core\Application;
use DevCraft\Core\Abstracts\AbstractPage;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Services\PrimaryKeyHintService;

/**
 * Создание / редактирование донора.
 */
final class EditDonorPage extends AbstractPage {

	public function handle(): array {
		$id = (int) ($_GET['id'] ?? 0);
		/** @var DonorRepository $repo */
		$repo = Application::instance()->database()->repository(Donor::class);
		/** @var Donor|null $item */
		$item = $id > 0? $repo->findOneById($id) : NULL;
		$mod  = ParserKitIdentity::mod();

		$this->addBreadcrumb(__('Доноры'), '?mod=' . $mod . '&action=donors');
		$this->addBreadcrumb($item? __('Редактирование') : __('Новый донор'));

		$fields = $item?->getSchemaFields() ?? [];
		$pkHints = (new PrimaryKeyHintService())->rank($fields);

		return [
			'view' => 'parserkit/edit_donor.twig',
			'data' => [
				'page_title' => $item? __('Редактирование донора') : __('Новый донор'),
				'item'       => [
					'id'                => $item?->id() ?? 0,
					'name'              => $item?->name ?? '',
					'url'               => $item?->url ?? '',
					'list_node'         => $item?->list_node ?? '',
					'last_probe_status' => $item?->last_probe_status ?? 'never',
					'last_probe_error'  => $item?->last_probe_error ?? '',
					'active'            => $item?->active ?? true,
					'schema_fields'     => $fields,
				],
				'primary_key_candidates' => $pkHints,
				'list_url'                 => '?mod=' . $mod . '&action=donors',
			],
		];
	}

}
