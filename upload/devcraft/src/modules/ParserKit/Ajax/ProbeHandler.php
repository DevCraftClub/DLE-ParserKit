<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Ajax;

use DevCraft\Core\Application;
use DevCraft\Core\Http\AjaxRequest;
use DevCraft\Core\Http\JsonResponse;
use DevCraft\Core\Interfaces\AjaxHandlerInterface;
use DevCraft\Core\Interfaces\ResponseInterface;
use DateTimeImmutable;
use DevCraft\Modules\ParserKit\Donor\DonorDriverRegistry;
use DevCraft\Modules\ParserKit\Donor\Feed\FeedDonorDriver;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\RequestSchema;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Repositories\RequestSchemaRepository;
use DevCraft\Modules\ParserKit\Services\BrokenTagService;
use DevCraft\Modules\ParserKit\Services\DonorProbeCoordinator;
use DevCraft\Modules\ParserKit\Services\PrimaryKeyHintService;

/**
 * Повторный опрос схемы запроса донора.
 */
final class ProbeHandler implements AjaxHandlerInterface {

	/**
	 * Точка входа: разбор запроса и ответ.
	 *
	 * @param   AjaxRequest  $request  AJAX-запрос.
	 *
	 * @return ResponseInterface HTTP/JSON-ответ для AJAX.
	 */
	public function handle(AjaxRequest $request): ResponseInterface {
		/** @var DonorRepository $repo */
		$repo = Application::instance()->database()->repository(Donor::class);
		$id   = (int) ($request->data['id'] ?? 0);
		$item = $repo->findOneById($id);

		if($item === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
		}

		$prefix = trim((string) ($request->data['probe_prefix'] ?? RequestSchema::PREFIX_QUERY));
		$schema = $item->schemaByPrefix($prefix !== ''? $prefix : RequestSchema::PREFIX_QUERY);

		if($schema === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Схема запроса не найдена'), 'not_found', 404);
		}

		$search = array_key_exists('search', $request->data)
			? trim((string) $request->data['search'])
			: NULL;
		$coordinator = new DonorProbeCoordinator();
		$phrase = $search ?? (string) ($schema->search_default ?? '');
		$fetched = $coordinator->fetchSchema($item, $schema, $phrase);
		$probe = $fetched['probe'];
		$schema->last_probed_at = new DateTimeImmutable();
		/** @var RequestSchemaRepository $schemas */
		$schemas = Application::instance()->database()->repository(RequestSchema::class);

		if(!$probe->isSuccess()) {
			$schema->last_probe_status = 'error';
			$schema->last_probe_error  = $probe->error;
			$repo->saveEntity($item);
			$schemas->saveEntity($schema);

			return JsonResponse::ok([
				'last_probe_status' => $schema->last_probe_status,
				'probe_error'       => $probe->error,
			]);
		}

		$driver = DonorDriverRegistry::get($item->parse_type);
		$snapshot = $driver instanceof FeedDonorDriver
			? $driver->discoverSchema(
				$probe,
				$schema->isMany()? $schema->list_node : '',
				[],
				$schema->schemaFields(),
				'keep',
				$schema->prefix,
			)
			: $driver->discoverSchema($probe, $schema->isMany()? $schema->list_node : '');
		$fields = $snapshot->fieldsToArray();
		$schema->last_probe_status = 'success';
		$schema->last_probe_error  = NULL;
		$schema->replaceSchemaFields($fields);

		if(trim($schema->primary_key_path ?? '') === '') {
			$ranked = (new PrimaryKeyHintService())->rank($fields);
			$schema->primary_key_path = $ranked[0] ?? NULL;
		}

		if($driver instanceof FeedDonorDriver) {
			$tree = $schema->isMany()
				? $driver->extractFirstItemTree($probe, $schema->list_node)
				: $driver->cardRoot($probe);
			$schema->replaceSampleTree(is_array($tree)? $tree : NULL);
		}

		$repo->saveEntity($item);
		$schemas->saveEntity($schema);
		(new BrokenTagService())->refreshForDonor($item);

		$payload = [
			'schema'                 => $snapshot->toArray(),
			'fields'                 => $fields,
			'primary_key_candidates' => $snapshot->primary_key_candidates,
			'list_node'              => $snapshot->list_node,
			'list_node_candidates'   => $snapshot->list_node_candidates,
			'last_probe_status'      => $schema->last_probe_status,
		];
		$sample = $schema->sampleTree();

		if($sample !== NULL) {
			$payload['sample_record'] = $sample;
		}

		return JsonResponse::ok($payload);
	}

}
