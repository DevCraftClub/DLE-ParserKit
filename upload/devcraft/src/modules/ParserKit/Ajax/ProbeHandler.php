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
 * Повторный опрос схемы донора.
 */
final class ProbeHandler implements AjaxHandlerInterface {

	public function handle(AjaxRequest $request): ResponseInterface {
		/** @var DonorRepository $repo */
		$repo = Application::instance()->database()->repository(Donor::class);
		$id   = (int) ($request->data['id'] ?? 0);
		$item = $repo->findOneById($id);

		if($item === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
		}

		$coordinator = new DonorProbeCoordinator();
		$result = $coordinator->probeExisting($item);
		$repo->saveEntity($result['donor']);

		if($result['snapshot'] === NULL) {
			return JsonResponse::ok([
				'last_probe_status' => $result['donor']->last_probe_status,
				'probe_error'       => $result['probe_error'],
			]);
		}

		return JsonResponse::ok([
			'schema'                => $result['snapshot']->fieldsToArray(),
			'primary_key_candidates'=> $result['snapshot']->primary_key_candidates,
			'list_node'             => $result['snapshot']->list_node,
			'list_node_candidates'  => $result['snapshot']->list_node_candidates,
			'last_probe_status'     => $result['donor']->last_probe_status,
		]);
	}

}
