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
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Repositories\FillTemplateRepository;
use DevCraft\Modules\ParserKit\Services\BrokenTagService;
use DevCraft\Modules\ParserKit\Services\CopyHelper;

/**
 * CRUD шаблонов заполнения.
 */
final class TemplateHandler implements AjaxHandlerInterface {

	public function handle(AjaxRequest $request): ResponseInterface {
		/** @var FillTemplateRepository $repo */
		$repo = Application::instance()->database()->repository(FillTemplate::class);
		/** @var DonorRepository $donorRepo */
		$donorRepo = Application::instance()->database()->repository(Donor::class);

		if($request->method === 'template_copy') {
			$id  = (int) ($request->data['id'] ?? 0);
			$src = $repo->findOneById($id);

			if($src === NULL) {
				return JsonResponse::fail(__('Ошибка'), __('Шаблон не найден'), 'not_found', 404);
			}

			$newName = trim((string) ($request->data['name'] ?? ''));

			if($newName === '') {
				$newName = CopyHelper::uniqueName(
					$src->name,
					static fn(string $n): bool => $repo->isNameTaken($src->donor_id, $n),
				);
			}

			$clone = new FillTemplate();
			$clone->donor_id = $src->donor_id;
			$clone->name = $newName;
			$clone->condition = $src->condition;
			$clone->condition_relation = $src->condition_relation;
			$clone->template_type = $src->template_type;
			$clone->field_graph = $src->field_graph;
			$clone->primary_key_path = $src->primary_key_path;
			$clone->active = $src->active;
			$repo->saveEntity($clone);

			return JsonResponse::ok(['id' => $clone->id()], __('Скопировано'));
		}

		if($request->method === 'template_delete') {
			$id   = (int) ($request->data['id'] ?? 0);
			$item = $repo->findOneById($id);

			if($item === NULL) {
				return JsonResponse::fail(__('Ошибка'), __('Шаблон не найден'), 'not_found', 404);
			}

			$repo->deleteEntity($item);

			return JsonResponse::ok(['id' => $id], __('Удалено'));
		}

		if($request->method === 'template_toggle') {
			$id   = (int) ($request->data['id'] ?? 0);
			$item = $repo->findOneById($id);

			if($item === NULL) {
				return JsonResponse::fail(__('Ошибка'), __('Шаблон не найден'), 'not_found', 404);
			}

			$item->active = !$item->active;
			$repo->saveEntity($item);

			return JsonResponse::ok([
				'id'     => $item->id(),
				'active' => $item->active,
			], $item->active? __('Включено') : __('Отключено'));
		}

		$id       = (int) ($request->data['id'] ?? 0);
		$donorId  = (int) ($request->data['donor_id'] ?? 0);
		$name     = trim((string) ($request->data['name'] ?? ''));
		$pkPath   = trim((string) ($request->data['primary_key_path'] ?? ''));
		$graphRaw = $request->data['field_graph'] ?? '{}';

		if($name === '' || $donorId <= 0) {
			return JsonResponse::fail(__('Ошибка'), __('Укажите донора и имя шаблона'), 'validation', 422);
		}

		$donor = $donorRepo->findOneById($donorId);

		if($donor === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
		}

		$item = $id > 0? $repo->findOneById($id) : new FillTemplate();

		if($id > 0 && $item === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Шаблон не найден'), 'not_found', 404);
		}

		if($repo->isNameTaken($donorId, $name, $id > 0? $id : NULL)) {
			return JsonResponse::fail(__('Ошибка'), __('Имя шаблона уже занято у этого донора'), 'validation', 422);
		}

		if(is_array($graphRaw)) {
			$graphRaw = json_encode($graphRaw, JSON_UNESCAPED_UNICODE);
		}

		$templateType = $request->data['template_type'] ?? 'addnews,editnews';

		if(is_array($templateType)) {
			$parts = array_values(array_filter(array_map(
				static fn(mixed $v): string => trim((string) $v),
				$templateType,
			), static fn(string $v): bool => $v !== ''));
			$templateType = $parts !== []? implode(',', $parts) : 'addnews,editnews';
		} else {
			$templateType = trim((string) $templateType) ?: 'addnews,editnews';
		}

		$item->donor_id = $donorId;
		$item->name = $name;
		$item->template_type = $templateType;
		$item->condition = (string) ($request->data['condition'] ?? '[]');
		$item->condition_relation = (string) ($request->data['condition_relation'] ?? 'and');
		$item->field_graph = (string) $graphRaw;
		$item->primary_key_path = $pkPath;
		$item->active = !array_key_exists('active', $request->data) || !empty($request->data['active']);

		$broken = (new BrokenTagService())->refreshTemplate($item, $donor);
		$repo->saveEntity($item);

		return JsonResponse::ok([
			'id'              => $item->id(),
			'has_broken_tags' => $broken,
			'redirect'        => '?mod=parserkit&action=templates&donor_id=' . $donorId,
		], __('Сохранено'));
	}

}
