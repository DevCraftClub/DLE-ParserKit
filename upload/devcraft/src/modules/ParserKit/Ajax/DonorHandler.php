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
use DevCraft\Modules\ParserKit\Services\ConfigExchange;
use DevCraft\Modules\ParserKit\Services\DonorProbeCoordinator;
use DevCraft\Modules\ParserKit\Services\DonorRequestAuth;

/**
 * CRUD доноров (с опциональным опросом при сохранении).
 */
final class DonorHandler implements AjaxHandlerInterface {

	public function handle(AjaxRequest $request): ResponseInterface {
		/** @var DonorRepository $repo */
		$repo = Application::instance()->database()->repository(Donor::class);

		if($request->method === 'donor_export' || $request->method === 'donor_import') {
			return $this->exchange($request, $repo);
		}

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

		$id       = (int) ($request->data['id'] ?? 0);
		$name     = trim((string) ($request->data['name'] ?? ''));
		$url      = trim((string) ($request->data['url'] ?? ''));
		$runProbe = !array_key_exists('run_probe', $request->data) || !empty($request->data['run_probe']);
		$active   = !array_key_exists('active', $request->data) || !empty($request->data['active']);
		$rebuild  = !empty($request->data['rebuild_schema']);

		$listNode = $this->resolveListNode($request->data);
		$terminals = $this->resolveTerminals($request->data);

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

		$requestParams = $this->resolveRequestParams($request->data);
		$searchDefault = array_key_exists('search_default', $request->data)
			? trim((string) $request->data['search_default'])
			: NULL;
		$schemaMeta = $this->resolveSchemaMeta($request->data);
		$search = array_key_exists('search', $request->data)
			? trim((string) $request->data['search'])
			: NULL;
		$schemaMerge = trim((string) ($request->data['schema_merge'] ?? 'keep'));
		$auth = $this->resolveAuth($request->data);
		$recordUrl = array_key_exists('record_url', $request->data)
			? trim((string) $request->data['record_url'])
			: NULL;

		$coordinator = new DonorProbeCoordinator();

		try {
			$result = $coordinator->saveDonor(
				$repo,
				$existing,
				$name,
				$url,
				$listNode,
				$runProbe || $rebuild,
				$terminals,
				$rebuild,
				$requestParams,
				$searchDefault,
				$schemaMeta,
				$search,
				$schemaMerge,
				$auth,
				$recordUrl,
				!empty($request->data['schema_replace']),
			);
		} catch(\Throwable $e) {
			return JsonResponse::fail(__('Ошибка'), $e->getMessage(), 'validation', 422);
		}

		$result['donor']->active = $active;
		$repo->saveEntity($result['donor']);

		$payload = [
			'id'                => $result['donor']->id(),
			'last_probe_status' => $result['donor']->last_probe_status,
			'list_node'         => $result['donor']->list_node ?? '',
		];

		if($result['snapshot'] !== NULL) {
			$payload['schema'] = $result['snapshot']->toArray();
		} else {
			$payload['schema'] = [
				'list_node'              => $result['donor']->list_node ?? '',
				'list_node_candidates'   => [],
				'fields'                 => $result['donor']->getSchemaFields(),
				'primary_key_candidates' => [],
			];
		}

		$sample = $result['donor']->getSampleRecord();

		if($sample !== NULL) {
			$payload['sample_record'] = $sample;
		}

		if($result['probe_error'] !== NULL) {
			$payload['probe_error'] = $result['probe_error'];
		}

		return JsonResponse::ok($payload, __('Сохранено'));
	}

	private function exchange(AjaxRequest $request, DonorRepository $repo): ResponseInterface {
		$exchange = new ConfigExchange();

		try {
			if($request->method === 'donor_export') {
				$item = $repo->findOneById((int) ($request->data['id'] ?? 0));

				if($item === NULL) {
					return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
				}

				return JsonResponse::ok([
					'filename' => $exchange->downloadName($item->name, 'donor'),
					'file'     => $exchange->donorFile($item),
				]);
			}

			$file = $exchange->read($request->data['config'] ?? []);
			$exchange->requireKind($file, ConfigExchange::KIND_DONOR);
			$mode = (string) ($request->data['mode'] ?? 'create');
			$id = (int) ($request->data['id'] ?? 0);

			if($mode === 'replace') {
				$item = $repo->findOneById($id);

				if($item === NULL) {
					return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
				}

				$exchange->fillDonor($item, $file, true);

				if($repo->isNameTaken($item->name, $item->id())) {
					return JsonResponse::fail(__('Ошибка'), __('Имя донора уже занято'), 'validation', 422);
				}
			} else {
				$item = new Donor();
				$exchange->fillDonor($item, $file, false);
				$item->name = $exchange->freeName(
					$item->name,
					static fn(string $name): bool => $repo->isNameTaken($name),
				);
			}

			$repo->saveEntity($item);
		} catch(\Throwable $e) {
			return JsonResponse::fail(__('Ошибка'), $e->getMessage(), 'validation', 422);
		}

		return JsonResponse::ok(['id' => $item->id()], __('Сохранено'));
	}

	/**
	 * @param   array<string, mixed>  $data
	 */
	private function resolveListNode(array $data): ?string {
		$choice = (string) ($data['list_node_choice'] ?? '');

		if($choice === 'auto') {
			return NULL;
		}

		if($choice === 'root') {
			return '';
		}

		if(str_starts_with($choice, 'pick:')) {
			return substr($choice, 5);
		}

		if(array_key_exists('list_node', $data)) {
			return (string) $data['list_node'];
		}

		return NULL;
	}

	/**
	 * @param   array<string, mixed>  $data
	 *
	 * @return list<string>|null
	 */
	private function resolveTerminals(array $data): ?array {
		if(!array_key_exists('schema_terminals', $data)) {
			return NULL;
		}

		$raw = $data['schema_terminals'];

		if(is_string($raw)) {
			$decoded = json_decode($raw, true);
			$raw = is_array($decoded)? $decoded : (preg_split('/\s*,\s*/', $raw) ?: []);
		}

		if(!is_array($raw)) {
			return [];
		}

		$out = [];

		foreach($raw as $item) {
			$path = trim((string) $item);

			if($path !== '') {
				$out[] = $path;
			}
		}

		return array_values(array_unique($out));
	}

	/**
	 * @param   array<string, mixed>  $data
	 *
	 * @return list<array{name:string,value:string}>|null
	 */
	private function resolveRequestParams(array $data): ?array {
		if(!array_key_exists('request_params', $data)) {
			return NULL;
		}

		$raw = $data['request_params'];

		if(is_string($raw)) {
			$decoded = json_decode($raw, true);
			$raw = is_array($decoded)? $decoded : [];
		}

		if(!is_array($raw)) {
			return [];
		}

		$out = [];

		foreach($raw as $row) {
			if(!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));

			if($name === '') {
				continue;
			}

			$out[] = [
				'name'  => $name,
				'value' => (string) ($row['value'] ?? ''),
			];
		}

		return $out;
	}

	/**
	 * @param   array<string, mixed>  $data
	 *
	 * @return array<string, mixed>|null
	 */
	private function resolveAuth(array $data): ?array {
		if(!array_key_exists('auth', $data)) {
			return NULL;
		}

		$raw = $data['auth'];

		if(is_string($raw)) {
			$decoded = json_decode($raw, true);
			$raw = is_array($decoded)? $decoded : [];
		}

		if(!is_array($raw)) {
			$raw = [];
		}

		return (new DonorRequestAuth())->normalize($raw);
	}

	/**
	 * @param   array<string, mixed>  $data
	 *
	 * @return list<array{path:string,alias?:string,data_type?:string}>|null
	 */
	private function resolveSchemaMeta(array $data): ?array {
		if(!array_key_exists('schema_meta', $data)) {
			return NULL;
		}

		$raw = $data['schema_meta'];

		if(is_string($raw)) {
			$decoded = json_decode($raw, true);
			$raw = is_array($decoded)? $decoded : [];
		}

		if(!is_array($raw)) {
			return [];
		}

		$out = [];

		foreach($raw as $row) {
			if(!is_array($row)) {
				continue;
			}

			$path = trim((string) ($row['path'] ?? ''));

			if($path === '') {
				continue;
			}

			$item = ['path' => $path];

			if(array_key_exists('alias', $row)) {
				$item['alias'] = (string) $row['alias'];
			}

			if(array_key_exists('data_type', $row)) {
				$item['data_type'] = (string) $row['data_type'];
			}

			if(array_key_exists('description', $row)) {
				$item['description'] = trim((string) $row['description']);
			}

			if(array_key_exists('role', $row)) {
				$item['role'] = (string) $row['role'];
			}

			if(array_key_exists('sample', $row)) {
				$item['sample'] = (string) $row['sample'];
			}

			if(array_key_exists('present', $row)) {
				$item['present'] = !empty($row['present']);
			}

			$out[] = $item;
		}

		return $out;
	}

}
