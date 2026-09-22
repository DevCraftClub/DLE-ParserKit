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
use DevCraft\Modules\ParserKit\Services\PrimaryKeyHintService;

/**
 * Создание / редактирование шаблона заполнения.
 */
final class EditTemplatePage extends AbstractPage {

	public function handle(): array {
		$id = (int) ($_GET['id'] ?? 0);
		$donorPreset = (int) ($_GET['donor_id'] ?? 0);
		$mod = ParserKitIdentity::mod();

		/** @var FillTemplateRepository $repo */
		$repo = Application::instance()->database()->repository(FillTemplate::class);
		/** @var DonorRepository $donorRepo */
		$donorRepo = Application::instance()->database()->repository(Donor::class);
		$item = $id > 0? $repo->findOneById($id) : NULL;

		$this->addBreadcrumb(__('Шаблоны'), '?mod=' . $mod . '&action=templates');
		$this->addBreadcrumb($item? __('Редактирование') : __('Новый шаблон'));

		$donorOpts = [];
		$schemaFields = [];
		$pkCandidates = [];

		foreach($donorRepo->findAllOrdered() as $donor) {
			if(!$donor->hasSchema()) {
				continue;
			}

			$donorOpts[$donor->id()] = $donor->name;
		}

		$selectedDonorId = $item?->donor_id ?? $donorPreset;

		if($selectedDonorId > 0) {
			$donor = $donorRepo->findOneById($selectedDonorId);

			if($donor !== NULL) {
				$schemaFields = array_values(array_filter(
					$donor->getSchemaFields(),
					static fn(array $f): bool => !empty($f['present']),
				));
				$pkCandidates = (new PrimaryKeyHintService())->rank($schemaFields);
			}
		}

		$graph = $item?->getFieldGraphArray() ?? [
			'nodes'           => [],
			'edges'           => [],
			'primaryKeyPath'  => '',
			'mappings'        => [],
		];

		if($item !== NULL && $item->primary_key_path !== '') {
			$graph['primaryKeyPath'] = $item->primary_key_path;
		}

		return [
			'view' => 'parserkit/edit_template.twig',
			'data' => [
				'page_title' => $item? __('Редактирование шаблона') : __('Новый шаблон'),
				'item'       => [
					'id'                 => $item?->id() ?? 0,
					'donor_id'           => $selectedDonorId,
					'name'               => $item?->name ?? '',
					'condition'          => $item?->condition ?? '[]',
					'condition_relation' => $item?->condition_relation ?? 'and',
					'template_type'      => $item?->template_type ?? 'addnews,editnews',
					'type_list'          => $item?->typeList() ?? ['addnews', 'editnews'],
					'field_graph'        => json_encode($graph, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
					'primary_key_path'   => $item?->primary_key_path ?? ($pkCandidates[0] ?? ''),
					'has_broken_tags'    => $item?->has_broken_tags ?? false,
					'active'             => $item?->active ?? true,
				],
				'donors'               => $donorOpts,
				'schema_fields'        => $schemaFields,
				'primary_key_candidates'=> $pkCandidates,
				'condition_fields'     => $this->buildConditionFields($schemaFields),
				'list_url'             => '?mod=' . $mod . '&action=templates',
			],
		];
	}

	/**
	 * @param   list<array<string, mixed>>  $schemaFields
	 *
	 * @return list<array<string, string>>
	 */
	private function buildConditionFields(array $schemaFields): array {
		$fields = [
			['source' => 'news', 'name' => 'title', 'label' => __('Заголовок новости')],
			['source' => 'news', 'name' => 'short_story', 'label' => __('Краткое описание')],
			['source' => 'category', 'name' => 'category', 'label' => __('Категория (id)')],
			['source' => 'xfields', 'name' => 'xfield', 'label' => __('Доп. поле')],
		];

		foreach($schemaFields as $field) {
			$path = (string) ($field['path'] ?? '');

			if($path === '') {
				continue;
			}

			$fields[] = [
				'source' => 'donor_record',
				'name'   => $path,
				'label'  => (string) ($field['label'] ?? $path),
			];
		}

		return $fields;
	}

}
