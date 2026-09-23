<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Ajax;

use DevCraft\Core\Application;
use DevCraft\Core\Http\AjaxRequest;
use DevCraft\Core\Http\JsonResponse;
use DevCraft\Core\Interfaces\AjaxHandlerInterface;
use DevCraft\Core\Interfaces\ResponseInterface;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Services\BrokenTagService;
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

		$search = array_key_exists('search', $request->data)
			? trim((string) $request->data['search'])
			: NULL;
		$schemaMerge = trim((string) ($request->data['schema_merge'] ?? 'keep'));

		$coordinator = new DonorProbeCoordinator();

		try {
			$result = $coordinator->probeExisting($item, $search, $schemaMerge);
		} catch(\Throwable $e) {
			return JsonResponse::fail(__('Ошибка'), $e->getMessage(), 'validation', 422);
		}

		$repo->saveEntity($result['donor']);
		(new BrokenTagService())->refreshForDonor($result['donor']);

		if($result['snapshot'] === NULL) {
			return JsonResponse::ok([
				'last_probe_status' => $result['donor']->last_probe_status,
				'probe_error'       => $result['probe_error'],
			]);
		}

		$snap = $result['snapshot'];
		$payload = [
			'schema'                 => $snap->toArray(),
			'fields'                 => $snap->fieldsToArray(),
			'primary_key_candidates' => $snap->primary_key_candidates,
			'list_node'              => $snap->list_node,
			'list_node_candidates'   => $snap->list_node_candidates,
			'last_probe_status'      => $result['donor']->last_probe_status,
		];

		$sample = $result['donor']->getSampleRecord();

		if($sample !== NULL) {
			$payload['sample_record'] = $sample;
		}

		return JsonResponse::ok($payload);
	}

}
