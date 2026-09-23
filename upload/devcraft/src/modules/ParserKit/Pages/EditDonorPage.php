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
		$listNode = $item?->list_node;
		$choice = 'auto';

		if($listNode === '') {
			$choice = 'root';
		} elseif($listNode !== NULL) {
			$choice = 'custom';
		}

		$candidates = [''];

		foreach($fields as $f) {
			$path = (string) ($f['path'] ?? '');

			if($path !== '' && !str_contains($path, '.')) {
				$candidates[] = $path;
			}
		}

		$candidates = array_values(array_unique($candidates));

		return [
			'view' => 'parserkit/edit_donor.twig',
			'data' => [
				'page_title' => $item? __('Редактирование донора') : __('Новый донор'),
				'item'       => [
					'id'                => $item?->id() ?? 0,
					'name'              => $item?->name ?? '',
					'url'               => $item?->url ?? '',
					'record_url'        => $item?->record_url ?? '',
					'list_node'         => $listNode ?? '',
					'list_node_choice'  => $choice,
					'last_probe_status' => $item?->last_probe_status ?? 'never',
					'last_probe_error'  => $item?->last_probe_error ?? '',
					'active'            => $item?->active ?? true,
					'schema_fields'     => $fields,
					'request_params'    => $item?->getRequestParams() ?? [],
					'search_default'    => $item?->search_default ?? '',
					'auth'              => $item?->getAuth() ?? ['type' => 'none'],
				],
				'list_node_candidates'   => $candidates,
				'primary_key_candidates' => $pkHints,
				'list_url'               => '?mod=' . $mod . '&action=donors',
			],
		];
	}

}
