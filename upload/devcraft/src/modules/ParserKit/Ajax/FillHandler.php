<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Ajax;

use DevCraft\Core\Application;
use DevCraft\Core\Http\AjaxRequest;
use DevCraft\Core\Http\Attribute\AccessRole;
use DevCraft\Core\Http\JsonResponse;
use DevCraft\Core\Interfaces\AjaxHandlerInterface;
use DevCraft\Core\Interfaces\ResponseInterface;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Repositories\FillTemplateRepository;
use DevCraft\Modules\ParserKit\Services\FillService;
use DevCraft\Modules\ParserKit\Services\ProbeService;

/**
 * Заполнение формы новости (права add/edit news, не админ модуля).
 */
#[AccessRole(AccessRole::PUBLIC)]
final class FillHandler implements AjaxHandlerInterface {

	/**
	 * Точка входа: разбор запроса и ответ.
	 *
	 * @param   AjaxRequest  $request  AJAX-запрос.
	 *
	 * @return ResponseInterface HTTP/JSON-ответ для AJAX.
	 */
	public function handle(AjaxRequest $request): ResponseInterface {
		$gateEvent = $this->sessionFillEvent($request);

		if (!$this->canFillNews($gateEvent)) {
			return JsonResponse::fail(__('Ошибка'), __('Недостаточно прав для заполнения новости'), 'forbidden', 403);
		}

		$fill = new FillService();

		if ($request->method === 'fill_store_file') {
			$target = trim((string) ($request->data['target'] ?? ''));
			$value  = trim((string) ($request->data['value'] ?? ''));

			if ($target === '' || $value === '') {
				return JsonResponse::fail(__('Ошибка'), __('Не указан файл'), 'validation', 422);
			}

			$result = $fill->storeRemoteFile($target, $value);

			if (!$result['ok']) {
				return JsonResponse::fail(__('Ошибка'), $result['error'], 'store_error', 422);
			}

			return JsonResponse::ok([
				'value' => $result['value'],
				'error' => (string) ($result['error'] ?? ''),
			]);
		}

		if ($request->method === 'fill_donors') {
			/** @var DonorRepository $repo */
			$repo = Application::instance()->database()->repository(Donor::class);

			return JsonResponse::ok(['items' => $fill->activeDonors($repo)]);
		}

		$donorId     = (int) ($request->data['donor_id'] ?? 0);
		$templateId  = (int) ($request->data['template_id'] ?? 0);
		$newsContext = is_array($request->data['news_context'] ?? NULL)
			? $request->data['news_context']
			: [];
		// Режим add/edit — только из fill_gate (уже проверен в canFillNews).
		$newsContext['event'] = $gateEvent;

		/** @var DonorRepository $donorRepo */
		$donorRepo = Application::instance()->database()->repository(Donor::class);
		/** @var FillTemplateRepository $tplRepo */
		$tplRepo = Application::instance()->database()->repository(FillTemplate::class);

		$donor = $donorRepo->findOneById($donorId);

		if ($donor === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
		}

		if ($request->method === 'fill_templates') {
			$resolved = $fill->resolveTemplates($tplRepo, $donorId, $newsContext);
			$payload  = ['items' => $resolved['items']];

			if ($resolved['auto_id'] !== NULL) {
				$payload['auto_id'] = $resolved['auto_id'];
			}

			return JsonResponse::ok($payload);
		}

		$template = $tplRepo->findOneById($templateId);

		if ($template === NULL || $template->donor_id !== $donorId) {
			return JsonResponse::fail(__('Ошибка'), __('Шаблон не найден'), 'not_found', 404);
		}

		$search     = array_key_exists('search', $request->data)
			? trim((string) $request->data['search'])
			: NULL;
		$formFields = is_array($request->data['form_fields'] ?? NULL)
			? $request->data['form_fields']
			: [];

		if ($formFields === [] && is_array($request->data['form_snapshot'] ?? NULL)) {
			$formFields = $request->data['form_snapshot'];
		}

		if ($request->method === 'fill_list') {
			try {
				$prefix  = trim((string) ($request->data['schema_prefix'] ?? 'query'));
				$result  = $fill->listRecords($donor, $template, $search, $formFields, $prefix);
				$payload = ['records' => $result['records']];

				// sample_tree в fill_list не отдаём — только список записей для формы новости.

				return JsonResponse::ok($payload);
			} catch (\Throwable $e) {
				return JsonResponse::fail(__('Ошибка'), $this->publicFillError($e), 'parse_error', 422);
			}
		}

		$key    = trim((string) ($request->data['key'] ?? ''));
		$prefix = trim((string) ($request->data['schema_prefix'] ?? 'query'));

		if ($request->method === 'fill_fetch') {
			if ($key === '') {
				return JsonResponse::fail(__('Ошибка'), __('Не указан ключ записи'), 'validation', 422);
			}

			try {
				return JsonResponse::ok(['record' => $fill->fetchRecord($donor, $template, $key, $search, $formFields, $prefix)->toArray()]);
			} catch (\Throwable $e) {
				return JsonResponse::fail(__('Ошибка'), $this->publicFillError($e), 'parse_error', 422);
			}
		}

		if ($request->method === 'fill_apply') {
			$allRows = (string) ($request->data['scope'] ?? '') === 'all';

			if (!$allRows && $key === '') {
				return JsonResponse::fail(__('Ошибка'), __('Не указан ключ записи'), 'validation', 422);
			}

			$formSnapshot = is_array($request->data['form_snapshot'] ?? NULL)
				? $request->data['form_snapshot']
				: [];
			$confirm      = !empty($request->data['confirm_overwrite']);

			try {
				$draft = $allRows
					? $fill->applyAll($donor, $template, $formSnapshot, $confirm, $search, $formFields)
					: $fill->applyDraft($donor, $template, $key, $formSnapshot, $confirm, $search, $formFields, $prefix);

				return JsonResponse::ok($draft->toArray());
			} catch (\Throwable $e) {
				return JsonResponse::fail(__('Ошибка'), $this->publicFillError($e), 'parse_error', 422);
			}
		}

		return JsonResponse::fail(__('Ошибка'), __('Неизвестный метод'), 'bad_method', 400);
	}

	/**
	 * Формирует безопасный текст ошибки для ответа заполнения.
	 *
	 * @param   \Throwable  $e  Параметр метода.
	 *
	 * @return string Строковый результат.
	 */
	private function publicFillError(\Throwable $e): string {
		$msg = trim($e->getMessage());

		if ($msg === '') {
			return __('Запрос не выполнен');
		}

		$rpcPrefix = __('Удалённый API вернул ошибку');

		if ($msg === $rpcPrefix || str_starts_with($msg, $rpcPrefix)) {
			return $rpcPrefix;
		}

		if (str_starts_with($msg, __('Сервер ответил ошибкой'))) {
			return (new ProbeService())->publicError($e);
		}

		$knownPrefixes = [
			__('Донор не разрешает'),
			__('Схема запроса не найдена'),
			__('Записей нет'),
			__('Запись с ключом'),
			__('Не указан'),
			__('Шаблон'),
			__('Нужен curl'),
			__('Адрес указывает'),
			__('URL должен'),
			__('Ответ сервера слишком большой'),
			__('Файл больше'),
			__('Пустой ответ'),
			__('Ошибка HTTP'),
			__('Запрос не выполнен'),
		];

		foreach ($knownPrefixes as $prefix) {
			if ($msg === $prefix || str_starts_with($msg, $prefix)) {
				return $msg;
			}
		}

		return (new ProbeService())->publicError($e);
	}

	/**
	 * Проверяет, можно ли заполнять новость текущим пользователем.
	 *
	 * @param   ?string  $gateEvent  Строковое значение.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	private function canFillNews(?string $gateEvent): bool {
		global $member_id, $user_group;

		if (empty($member_id['user_id'])) {
			return FALSE;
		}

		// Gate обязателен для всех (в т.ч. admin): привязка к открытой форме новости.
		if ($gateEvent === NULL) {
			return FALSE;
		}

		$gid   = (int) ($member_id['user_group'] ?? 0);
		$group = is_array($user_group[$gid] ?? NULL) ? $user_group[$gid] : [];

		if ($gateEvent === 'editnews') {
			return !empty($group['allow_edit']) || !empty($group['allow_all_edit']);
		}

		return !empty($group['allow_adds']);
	}

	/**
	 * Событие формы новости по fill_gate из сессии.
	 *
	 * @param   AjaxRequest  $request  AJAX-запрос.
	 *
	 * @return ?string Значение типа string или null.
	 */
	private function sessionFillEvent(AjaxRequest $request): ?string {
		global $member_id;

		$gate = trim((string) ($request->data['fill_gate'] ?? ''));

		if ($gate === '' || !preg_match('/^[a-f0-9]{32}$/', $gate)) {
			return NULL;
		}

		$gates = $_SESSION['parserkit_fill_gates'] ?? NULL;

		if (!is_array($gates) || !isset($gates[$gate])) {
			return NULL;
		}

		$row = $gates[$gate];

		// Старый формат (строка) — без user/TTL, больше не принимаем.
		if (!is_array($row)) {
			unset($_SESSION['parserkit_fill_gates'][$gate]);

			return NULL;
		}

		$eventRaw = $row['event'] ?? NULL;
		$event    = is_string($eventRaw) ? $eventRaw : '';
		$userId   = (int) ($row['user_id'] ?? 0);
		$exp      = (int) ($row['exp'] ?? 0);
		$current  = (int) ($member_id['user_id'] ?? 0);

		if ($event !== 'addnews' && $event !== 'editnews') {
			return NULL;
		}

		if ($userId <= 0 || $current <= 0 || $userId !== $current) {
			return NULL;
		}

		if ($exp <= 0 || $exp < time()) {
			unset($_SESSION['parserkit_fill_gates'][$gate]);

			return NULL;
		}

		return $event;
	}

}
