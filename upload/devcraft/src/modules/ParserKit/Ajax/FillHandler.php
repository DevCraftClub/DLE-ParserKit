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
use DevCraft\Modules\ParserKit\Services\FillService;

/**
 * Заполнение формы новости (права add/edit news, не админ модуля).
 */
final class FillHandler implements AjaxHandlerInterface {

	public function handle(AjaxRequest $request): ResponseInterface {
		if(!$this->canFillNews($request)) {
			// TODO: уточнить проверку прав группы DLE для editnews на фронтенде
			return JsonResponse::fail(__('Ошибка'), __('Недостаточно прав для заполнения новости'), 'forbidden', 403);
		}

		$fill = new FillService();

		if($request->method === 'fill_donors') {
			/** @var DonorRepository $repo */
			$repo = Application::instance()->database()->repository(Donor::class);

			return JsonResponse::ok(['items' => $fill->activeDonors($repo)]);
		}

		$donorId    = (int) ($request->data['donor_id'] ?? 0);
		$templateId = (int) ($request->data['template_id'] ?? 0);
		$newsContext = is_array($request->data['news_context'] ?? NULL)
			? $request->data['news_context']
			: [];

		/** @var DonorRepository $donorRepo */
		$donorRepo = Application::instance()->database()->repository(Donor::class);
		/** @var FillTemplateRepository $tplRepo */
		$tplRepo = Application::instance()->database()->repository(FillTemplate::class);

		$donor = $donorRepo->findOneById($donorId);

		if($donor === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
		}

		if($request->method === 'fill_templates') {
			$resolved = $fill->resolveTemplates($tplRepo, $donorId, $newsContext);
			$payload = ['items' => $resolved['items']];

			if($resolved['auto_id'] !== NULL) {
				$payload['auto_id'] = $resolved['auto_id'];
			}

			return JsonResponse::ok($payload);
		}

		$template = $tplRepo->findOneById($templateId);

		if($template === NULL || $template->donor_id !== $donorId) {
			return JsonResponse::fail(__('Ошибка'), __('Шаблон не найден'), 'not_found', 404);
		}

		$search = array_key_exists('search', $request->data)
			? trim((string) $request->data['search'])
			: NULL;

		if($request->method === 'fill_list') {
			try {
				$result = $fill->listRecords($donor, $template, $search);

				if($result['sample_tree'] !== NULL) {
					$donor->setSampleRecord($result['sample_tree']);
					$donorRepo->saveEntity($donor);
				}

				return JsonResponse::ok(['records' => $result['records']]);
			} catch(\Throwable $e) {
				return JsonResponse::fail(__('Ошибка'), $e->getMessage(), 'parse_error', 422);
			}
		}

		$key = trim((string) ($request->data['key'] ?? ''));

		if($request->method === 'fill_fetch') {
			if($key === '') {
				return JsonResponse::fail(__('Ошибка'), __('Не указан ключ записи'), 'validation', 422);
			}

			try {
				return JsonResponse::ok(['record' => $fill->fetchRecord($donor, $template, $key, $search)->toArray()]);
			} catch(\Throwable $e) {
				return JsonResponse::fail(__('Ошибка'), $e->getMessage(), 'parse_error', 422);
			}
		}

		if($request->method === 'fill_apply') {
			if($key === '') {
				return JsonResponse::fail(__('Ошибка'), __('Не указан ключ записи'), 'validation', 422);
			}

			$formSnapshot = is_array($request->data['form_snapshot'] ?? NULL)
				? $request->data['form_snapshot']
				: [];
			$confirm = !empty($request->data['confirm_overwrite']);

			try {
				$draft = $fill->applyDraft($donor, $template, $key, $formSnapshot, $confirm, $search);

				return JsonResponse::ok($draft->toArray());
			} catch(\Throwable $e) {
				return JsonResponse::fail(__('Ошибка'), $e->getMessage(), 'parse_error', 422);
			}
		}

		return JsonResponse::fail(__('Ошибка'), __('Неизвестный метод'), 'bad_method', 400);
	}

	private function canFillNews(AjaxRequest $request): bool {
		global $member_id, $user_group;

		if(empty($member_id['user_id'])) {
			return false;
		}

		if(function_exists('isAdmin') && isAdmin()) {
			return true;
		}

		$gid = (int) ($member_id['user_group'] ?? 0);
		$event = (string) ($request->data['news_context']['event'] ?? 'addnews');
		$group = is_array($user_group[$gid] ?? NULL)? $user_group[$gid] : [];

		if($event === 'editnews') {
			return !empty($group['allow_edit']) || !empty($group['allow_all_edit']);
		}

		return !empty($group['allow_adds']);
	}

}
