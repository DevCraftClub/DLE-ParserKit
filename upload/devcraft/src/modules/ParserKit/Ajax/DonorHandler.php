<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Ajax;

use DevCraft\Core\Application;
use DevCraft\Core\Http\AjaxRequest;
use DevCraft\Core\Http\JsonResponse;
use DevCraft\Core\Interfaces\AjaxHandlerInterface;
use DevCraft\Core\Interfaces\ResponseInterface;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Services\DonorProbeCoordinator;

/**
 * CRUD доноров (с опциональным опросом при сохранении).
 */
final class DonorHandler implements AjaxHandlerInterface {

	public function handle(AjaxRequest $request): ResponseInterface {
		/** @var DonorRepository $repo */
		$repo = Application::instance()->database()->repository(Donor::class);

		if($request->method === 'donor_delete') {
			$id   = (int) ($request->data['id'] ?? 0);
			$item = $repo->findOneById($id);

			if($item === NULL) {
				return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
			}

			$repo->deleteEntity($item);

			return JsonResponse::ok(['id' => $id]);
		}

		if($request->method === 'donor_toggle') {
			$id   = (int) ($request->data['id'] ?? 0);
			$item = $repo->findOneById($id);

			if($item === NULL) {
				return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
			}

			$item->active = !$item->active;
			$repo->saveEntity($item);

			return JsonResponse::ok(['id' => $item->id(), 'active' => $item->active]);
		}

		$id        = (int) ($request->data['id'] ?? 0);
		$name      = trim((string) ($request->data['name'] ?? ''));
		$url       = trim((string) ($request->data['url'] ?? ''));
		$listNode  = trim((string) ($request->data['list_node'] ?? ''));
		$runProbe  = !array_key_exists('run_probe', $request->data) || !empty($request->data['run_probe']);
		$active    = !array_key_exists('active', $request->data) || !empty($request->data['active']);

		if($name === '' || $url === '') {
			return JsonResponse::fail(__('Ошибка'), __('Укажите имя и URL'), 'validation', 422);
		}

		if($repo->isNameTaken($name, $id > 0? $id : NULL)) {
			return JsonResponse::fail(__('Ошибка'), __('Имя донора уже занято'), 'validation', 422);
		}

		$existing = $id > 0? $repo->findOneById($id) : NULL;

		if($id > 0 && $existing === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
		}

		$coordinator = new DonorProbeCoordinator();
		$result = $coordinator->saveDonor(
			$repo,
			$existing,
			$name,
			$url,
			$listNode !== ''? $listNode : NULL,
			$runProbe,
		);

		$result['donor']->active = $active;
		$repo->saveEntity($result['donor']);

		$payload = [
			'id'                => $result['donor']->id(),
			'last_probe_status' => $result['donor']->last_probe_status,
		];

		if($result['snapshot'] !== NULL) {
			$payload['schema'] = $result['snapshot']->toArray();
		}

		if($result['probe_error'] !== NULL) {
			$payload['probe_error'] = $result['probe_error'];
		}

		return JsonResponse::ok($payload, __('Сохранено'));
	}

}
