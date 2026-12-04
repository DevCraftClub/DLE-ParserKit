<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Ajax;

use DevCraft\Core\Application;
use DevCraft\Core\Http\AjaxRequest;
use DevCraft\Core\Http\JsonResponse;
use DevCraft\Core\Interfaces\AjaxHandlerInterface;
use DevCraft\Core\Interfaces\ResponseInterface;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Models\RequestSchema;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Repositories\FillTemplateRepository;
use DevCraft\Modules\ParserKit\Services\BrokenTagService;
use DevCraft\Modules\ParserKit\Services\ConfigExchange;
use DevCraft\Modules\ParserKit\Services\CopyHelper;
use DevCraft\Modules\ParserKit\Services\FieldMapper;
use DevCraft\Modules\ParserKit\Services\RecordContextBuilder;
use InvalidArgumentException;

/**
 * CRUD шаблонов заполнения.
 */
final class TemplateHandler implements AjaxHandlerInterface {

	/**
	 * Точка входа: разбор запроса и ответ.
	 *
	 * @param   AjaxRequest  $request  AJAX-запрос.
	 *
	 * @return ResponseInterface HTTP/JSON-ответ для AJAX.
	 */
	public function handle(AjaxRequest $request): ResponseInterface {
		/** @var FillTemplateRepository $repo */
		$repo = Application::instance()->database()->repository(FillTemplate::class);
		/** @var DonorRepository $donorRepo */
		$donorRepo = Application::instance()->database()->repository(Donor::class);

		if ($request->method === 'template_export' || $request->method === 'template_import') {
			return $this->exchange($request, $repo, $donorRepo);
		}

		if ($request->method === 'template_preview_expr') {
			return $this->previewExpr($request, $donorRepo);
		}

		if ($request->method === 'template_copy') {
			$id  = (int) ($request->data['id'] ?? 0);
			$src = $repo->findOneById($id);

			if ($src === NULL) {
				return JsonResponse::fail(__('Ошибка'), __('Шаблон не найден'), 'not_found', 404);
			}

			$newName = trim((string) ($request->data['name'] ?? ''));

			if ($newName === '') {
				$newName = CopyHelper::uniqueName(
					$src->name,
					static fn (string $n): bool => $repo->isNameTaken($src->donor_id, $n),
				);
			}

			$clone                     = new FillTemplate();
			$clone->donor_id           = $src->donor_id;
			$clone->name               = $newName;
			$clone->condition          = $src->condition;
			$clone->condition_relation = $src->condition_relation;
			$clone->template_type      = $src->template_type;
			$clone->field_graph        = $src->field_graph;
			$clone->list_label_expr    = $src->list_label_expr;
			$clone->active             = $src->active;
			$repo->saveEntity($clone);

			return JsonResponse::ok(['id' => $clone->id()], __('Скопировано'));
		}

		if ($request->method === 'template_delete') {
			$id   = (int) ($request->data['id'] ?? 0);
			$item = $repo->findOneById($id);

			if ($item === NULL) {
				return JsonResponse::fail(__('Ошибка'), __('Шаблон не найден'), 'not_found', 404);
			}

			$repo->deleteEntity($item);

			return JsonResponse::ok(['id' => $id], __('Удалено'));
		}

		if ($request->method === 'template_toggle') {
			$id   = (int) ($request->data['id'] ?? 0);
			$item = $repo->findOneById($id);

			if ($item === NULL) {
				return JsonResponse::fail(__('Ошибка'), __('Шаблон не найден'), 'not_found', 404);
			}

			$item->active = !$item->active;
			$repo->saveEntity($item);

			return JsonResponse::ok([
				'id'     => $item->id(),
				'active' => $item->active,
			], $item->active ? __('Включено') : __('Отключено'));
		}

		$id       = (int) ($request->data['id'] ?? 0);
		$donorId  = (int) ($request->data['donor_id'] ?? 0);
		$name     = trim((string) ($request->data['name'] ?? ''));
		$graphRaw = $request->data['field_graph'] ?? '{}';

		if ($name === '' || $donorId <= 0) {
			return JsonResponse::fail(__('Ошибка'), __('Укажите донора и имя шаблона'), 'validation', 422);
		}

		$donor = $donorRepo->findOneById($donorId);

		if ($donor === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
		}

		$item = $id > 0 ? $repo->findOneById($id) : new FillTemplate();

		if ($id > 0 && $item === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Шаблон не найден'), 'not_found', 404);
		}

		if ($repo->isNameTaken($donorId, $name, $id > 0 ? $id : NULL)) {
			return JsonResponse::fail(__('Ошибка'), __('Имя шаблона уже занято у этого донора'), 'validation', 422);
		}

		$normalizedGraph = $this->normalizeFieldGraph(
			is_array($graphRaw)
				? $graphRaw
				: (json_decode((string) $graphRaw, TRUE) ? : []),
		);
		$graphJson       = (string) json_encode($normalizedGraph, JSON_UNESCAPED_UNICODE);

		$templateType = $request->data['template_type'] ?? 'addnews,editnews';

		if (is_array($templateType)) {
			$parts        = array_values(array_filter(array_map(
				static fn (mixed $v): string => trim((string) $v),
				$templateType,
			),
				static fn (string $v): bool => $v !== ''));
			$templateType = $parts !== [] ? implode(',', $parts) : 'addnews,editnews';
		} else {
			$templateType = trim((string) $templateType) ? : 'addnews,editnews';
		}

		$item->donor_id           = $donorId;
		$item->name               = $name;
		$item->template_type      = $templateType;
		$item->condition          = (string) ($request->data['condition'] ?? '[]');
		$item->condition_relation = (string) ($request->data['condition_relation'] ?? 'and');
		$item->field_graph        = $graphJson;

		$item->list_label_expr = (string) ($request->data['list_label_expr'] ?? '');
		$item->active          = !array_key_exists('active', $request->data) || !empty($request->data['active']);

		$brokenService = new BrokenTagService();
		$schemaFields  = $donor->getSchemaFields();
		$broken        = $brokenService->refreshTemplate($item, $donor);
		$brokenNames   = $brokenService->listBrokenNames($item, $schemaFields);
		$brokenTargets = $brokenService->listBrokenTargets($item, $schemaFields);
		$repo->saveEntity($item);

		return JsonResponse::ok([
			'id'              => $item->id(),
			'has_broken_tags' => $broken,
			'broken_names'    => $brokenNames,
			'broken_targets'  => $brokenTargets,
			'pk_broken'       => $brokenService->isPrimaryKeyBroken($item, $schemaFields),
			'redirect'        => '?mod=parserkit&action=templates&donor_id=' . $donorId,
		], __('Сохранено'));
	}

	private function exchange(
		AjaxRequest            $request,
		FillTemplateRepository $repo,
		DonorRepository        $donorRepo,
	): ResponseInterface {
		$exchange = new ConfigExchange();

		try {
			if ($request->method === 'template_export') {
				$item = $repo->findOneById((int) ($request->data['id'] ?? 0));

				if ($item === NULL) {
					return JsonResponse::fail(__('Ошибка'), __('Шаблон не найден'), 'not_found', 404);
				}

				$donor     = $donorRepo->findOneById($item->donor_id);
				$donorName = $donor !== NULL ? $donor->name : '';

				return JsonResponse::ok([
					'filename' => $exchange->downloadName($item->name, 'template'),
					'file'     => $exchange->templateFile($item, $donorName),
				]);
			}

			$file = $exchange->read($request->data['config'] ?? []);
			$exchange->requireKind($file, ConfigExchange::KIND_TEMPLATE);
			$mode        = (string) ($request->data['mode'] ?? 'create');
			$id          = (int) ($request->data['id'] ?? 0);
			$pickedDonor = (int) ($request->data['donor_id'] ?? 0);
			$donor       = $pickedDonor > 0
				? $donorRepo->findOneById($pickedDonor)
				: $donorRepo->findByName($exchange->donorNameOf($file));

			if ($donor === NULL) {
				$donors = [];

				foreach ($donorRepo->findAllOrdered() as $row) {
					$donors[] = ['id' => $row->id(), 'name' => $row->name];
				}

				return JsonResponse::ok([
					'need_donor' => TRUE,
					'donors'     => $donors,
				], __('Выберите донора'));
			}

			if ($mode === 'replace') {
				$item = $repo->findOneById($id);

				if ($item === NULL) {
					return JsonResponse::fail(__('Ошибка'), __('Шаблон не найден'), 'not_found', 404);
				}

				$exchange->fillTemplate($item, $file, $donor->id());

				if ($repo->isNameTaken($donor->id(), $item->name, $item->id())) {
					return JsonResponse::fail(__('Ошибка'), __('Имя шаблона уже занято у этого донора'), 'validation', 422);
				}
			} else {
				$item = new FillTemplate();
				$exchange->fillTemplate($item, $file, $donor->id());
				$item->name = $exchange->freeName(
					$item->name,
					static fn (string $name): bool => $repo->isNameTaken($donor->id(), $name),
				);
			}

			(new BrokenTagService())->refreshTemplate($item, $donor);
			$repo->saveEntity($item);
		} catch (\Throwable $e) {
			return JsonResponse::fail(__('Ошибка'), $this->publicAdminError($e), 'validation', 422);
		}

		return JsonResponse::ok(['id' => $item->id()], __('Сохранено'));
	}

	/**
	 * Формирует безопасный текст ошибки для ответа админки.
	 *
	 * @param   \Throwable  $e  Параметр метода.
	 *
	 * @return string Строковый результат.
	 */
	private function publicAdminError(\Throwable $e): string {
		if ($e instanceof InvalidArgumentException) {
			$msg = trim($e->getMessage());

			return $msg !== '' ? $msg : __('Ошибка проверки данных');
		}

		return __('Операция не выполнена');
	}

	private function previewExpr(AjaxRequest $request, DonorRepository $donorRepo): ResponseInterface {
		$donorId = (int) ($request->data['donor_id'] ?? 0);
		$expr    = (string) ($request->data['expr'] ?? '');
		$donor   = $donorRepo->findOneById($donorId);

		if ($donor === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
		}

		$sample  = $this->previewSampleTree($donor);
		$builder = new RecordContextBuilder();
		$demo    = FALSE;

		if ($sample === NULL || $sample === []) {
			$context = $builder->buildDemo($donor->getSchemaFields());
			$demo    = TRUE;
		} else {
			$context = $builder->buildFromNested($sample, $donor->getSchemaFields());
		}

		[$preview, $warning] = (new FieldMapper())->renderExpr($expr, $context);

		if ($preview === '' && $warning === NULL) {
			$query = $context['query'] ?? NULL;

			if (is_array($query) && array_is_list($query) && $query !== []) {
				$warning = __('Условие не подошло ни к одной из ') . count($query) . __(' записей примера.');
			}
		}

		return JsonResponse::ok([
			'ok'      => $warning === NULL,
			'preview' => $preview,
			'warning' => $warning,
			'demo'    => $demo,
		]);
	}

	/**
	 * Образцы всех схем донора под своими префиксами (query / single / …).
	 *
	 * @param   Donor  $donor  Параметр метода.
	 *
	 * @return ?array Значение типа array или null.
	 */
	private function previewSampleTree(Donor $donor): ?array {
		$merged = [];

		foreach ($donor->requestSchemas as $schema) {
			if (!$schema instanceof RequestSchema) {
				continue;
			}

			$tree = $schema->sampleTree();

			if ($tree === NULL || $tree === []) {
				continue;
			}

			$prefix = trim($schema->prefix);

			if ($prefix === '') {
				continue;
			}

			if (array_key_exists($prefix, $tree) && is_array($tree[$prefix])) {
				$merged[$prefix] = $tree[$prefix];
			} else {
				$merged[$prefix] = $tree;
			}
		}

		return $merged === [] ? NULL : $merged;
	}

	/**
	 * Канон field_graph: mappings только target/expr; nodes/edges отбрасываем.
	 *
	 * @param   array<string, mixed>  $graph
	 *
	 * @return array{primaryKeyPath:string,mappings:list<array{target:string,expr:string}>}
	 */
	private function normalizeFieldGraph(array $graph): array {
		$mappings = [];

		foreach ($graph['mappings'] ?? [] as $row) {
			if (!is_array($row)) {
				continue;
			}

			$target = trim((string) ($row['target'] ?? ''));
			$expr   = (string) ($row['expr'] ?? '');

			if ($target === '') {
				continue;
			}

			$mappings[] = [
				'target' => $target,
				'expr'   => $expr,
			];
		}

		return [
			'primaryKeyPath' => (string) ($graph['primaryKeyPath'] ?? ''),
			'mappings'       => $mappings,
		];
	}

}
