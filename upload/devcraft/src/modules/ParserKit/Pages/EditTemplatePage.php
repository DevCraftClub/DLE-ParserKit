<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Pages;

use DevCraft\Core\Application;
use DevCraft\Core\Abstracts\AbstractPage;
use DevCraft\Core\Support\DleDataService;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Repositories\FillTemplateRepository;
use DevCraft\Modules\ParserKit\Services\BrokenTagService;
use DevCraft\Modules\ParserKit\Services\Dto\DiscoveredField;
use DevCraft\Modules\ParserKit\Services\PrimaryKeyHintService;

/**
 * Создание / редактирование шаблона заполнения.
 */
final class EditTemplatePage extends AbstractPage {

	/**
	 * Точка входа: разбор запроса и ответ.
	 *
	 * @return array Массив результата.
	 */
	public function handle(): array {
		$id          = (int) ($_GET['id'] ?? 0);
		$donorPreset = (int) ($_GET['donor_id'] ?? 0);
		$mod         = ParserKitIdentity::mod();

		/** @var FillTemplateRepository $repo */
		$repo = Application::instance()->database()->repository(FillTemplate::class);
		/** @var DonorRepository $donorRepo */
		$donorRepo = Application::instance()->database()->repository(Donor::class);
		$item      = $id > 0 ? $repo->findOneById($id) : NULL;

		$this->addBreadcrumb(__('Шаблоны'), '?mod=' . $mod . '&action=templates');
		$this->addBreadcrumb($item ? __('Редактирование') : __('Новый шаблон'));

		$donorOpts    = [];
		$schemaFields = [];
		$pkCandidates = [];

		foreach ($donorRepo->findAllOrdered() as $donor) {
			if (!$donor->hasSchema()) {
				continue;
			}

			$donorOpts[$donor->id()] = $donor->name;
		}

		$selectedDonorId = $item?->donor_id ?? $donorPreset;
		$donorHasCard    = FALSE;

		if ($selectedDonorId > 0) {
			$donor = $donorRepo->findOneById($selectedDonorId);

			if ($donor !== NULL) {
				$donorHasCard = $donor->hasCardSchema();
				$schemaFields = array_values(array_filter(
					$donor->getSchemaFields(),
					static fn (array $f): bool => !empty($f['present']),
				));
				$pkCandidates = (new PrimaryKeyHintService())->rank($schemaFields);
			}
		}

		$leafFields = array_values(array_filter(
			$schemaFields,
			static fn (array $f): bool => (($f['role'] ?? DiscoveredField::ROLE_LEAF) !== DiscoveredField::ROLE_GROUP),
		));

		$graph = $item?->getFieldGraphArray() ?? [
			'nodes'          => [],
			'edges'          => [],
			'primaryKeyPath' => '',
			'mappings'       => [],
		];

		$schemaEmpty = $selectedDonorId > 0 && $leafFields === [];

		$brokenService = new BrokenTagService();
		$brokenNames   = [];
		$brokenTargets = [];
		$pkBroken      = FALSE;

		if ($item !== NULL && $selectedDonorId > 0) {
			$brokenNames   = $brokenService->listBrokenNames($item, $schemaFields);
			$brokenTargets = $brokenService->listBrokenTargets($item, $schemaFields);
			$pkBroken      = $brokenService->isPrimaryKeyBroken($item, $schemaFields);
		}

		return [
			'view' => 'parserkit/edit_template.twig',
			'data' => [
				'page_title'             => $item ? __('Редактирование шаблона') : __('Новый шаблон'),
				'item'                   => [
					'id'                 => $item?->id() ?? 0,
					'donor_id'           => $selectedDonorId,
					'name'               => $item?->name ?? '',
					'condition'          => $item?->condition ?? '[]',
					'condition_relation' => $item?->condition_relation ?? 'and',
					'template_type'      => $item?->template_type ?? 'addnews,editnews',
					'type_list'          => $item?->typeList() ?? ['addnews', 'editnews'],
					'field_graph'        => json_encode($graph, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),
					'list_label_expr'    => $item?->list_label_expr ?? '',
					'has_broken_tags'    => $item?->has_broken_tags ?? FALSE,
					'active'             => $item?->active ?? TRUE,
				],
				'donors'                 => $donorOpts,
				'schema_fields'          => $schemaFields,
				'leaf_fields'            => $leafFields,
				'schema_empty'           => $schemaEmpty,
				'news_fields'            => $this->buildNewsFields(),
				'categories'             => $this->categoryOptions(),
				'primary_key_candidates' => $pkCandidates,
				'condition_fields'       => $this->buildConditionFields($leafFields),
				'broken_names'           => $brokenNames,
				'broken_targets'         => $brokenTargets,
				'pk_broken'              => $pkBroken,
				'donor_has_card'         => $donorHasCard,
				'list_url'               => '?mod=' . $mod . '&action=templates',
			],
		];
	}

	/**
	 * Собирает список полей новости для выбора в шаблоне.
	 *
	 * @return array Массив результата.
	 */
	private function buildNewsFields(): array {
		$fields = [
			['value' => 'title', 'label' => __('Заголовок') . ' (title)'],
			['value' => 'category', 'label' => __('Категория') . ' (category)'],
			['value' => 'short_story', 'label' => __('Краткое описание') . ' (short_story)'],
			['value' => 'full_story', 'label' => __('Полный текст') . ' (full_story)'],
			['value' => 'tags', 'label' => __('Теги') . ' (tags)'],
			['value' => 'keywords', 'label' => __('Ключевые слова') . ' (keywords)'],
			['value' => 'descr', 'label' => __('Meta description') . ' (descr)'],
			['value' => 'alt_name', 'label' => __('ЧПУ') . ' (alt_name)'],
		];

		try {
			$xfields = DleDataService::postXfields();
		} catch (\Throwable) {
			$xfields = [];
		}

		foreach ($xfields as $name => $meta) {
			$name = (string) $name;

			if ($name === '') {
				continue;
			}

			$type     = is_array($meta) ? (string) ($meta['type'] ?? $meta['typefield'] ?? '') : '';
			$label    = is_array($meta) ? (string) ($meta['description'] ?? $meta['title'] ?? $name) : $name;
			$suffix   = $type !== '' ? ' (' . $name . ', ' . $type . ')' : ' (' . $name . ')';
			$fields[] = [
				'value' => 'xfields.' . $name,
				'label' => $label . $suffix,
			];
		}

		return $fields;
	}

	/**
	 * Варианты категорий DLE для формы.
	 *
	 * @return array
	 */
	private function categoryOptions(): array {
		global $cat_info;

		if (!is_array($cat_info)) {
			return [];
		}

		$out  = [];
		$walk = function (int $parent, int $depth) use (&$walk, &$out, $cat_info): void {
			foreach ($cat_info as $id => $row) {
				if (!is_array($row) || (int) ($row['parentid'] ?? 0) !== $parent) {
					continue;
				}

				$out[] = [
					'id'   => (string) (int) $id,
					'name' => str_repeat('— ', $depth) . (string) ($row['name'] ?? $id),
				];
				$walk((int) $id, $depth + 1);
			}
		};
		$walk(0, 0);

		return $out;
	}

	/**
	 * Поля для условий отбора шаблона.
	 *
	 * @param   array  $schemaFields
	 *
	 * @return array
	 */
	private function buildConditionFields(array $schemaFields): array {
		$fields = [
			['source' => 'news', 'name' => 'title', 'label' => __('Заголовок новости')],
			['source' => 'news', 'name' => 'short_story', 'label' => __('Краткое описание')],
		];

		try {
			$xfields = DleDataService::postXfields();
		} catch (\Throwable) {
			$xfields = [];
		}

		foreach ($xfields as $name => $meta) {
			$name = (string) $name;

			if ($name === '') {
				continue;
			}

			$label    = is_array($meta) ? (string) ($meta['description'] ?? $meta['title'] ?? $name) : $name;
			$fields[] = [
				'source' => 'xfields',
				'name'   => $name,
				'label'  => $label !== '' ? $label : $name,
			];
		}

		foreach ($schemaFields as $field) {
			$path = (string) ($field['path'] ?? '');

			if ($path === '') {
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
