<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DateTimeImmutable;
use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\Donor\DonorDriverRegistry;
use DevCraft\Modules\ParserKit\Donor\Feed\FeedDonorDriver;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Services\Dto\DiscoveredField;
use DevCraft\Modules\ParserKit\Services\Dto\SchemaSnapshot;
use RuntimeException;

/**
 * Сохранение донора и оркестрация опроса схемы.
 */
final class DonorProbeCoordinator {

	public function __construct(
		private readonly BrokenTagService $brokenTagService = new BrokenTagService(),
		private readonly SchemaDiscoveryService $schemaDiscovery = new SchemaDiscoveryService(),
		private readonly DonorUrlBuilder $urlBuilder = new DonorUrlBuilder(),
	) {}

	/**
	 * @param   list<array{name?:string,value?:string}>|null  $requestParams
	 * @param   list<array{path:string,alias?:string,data_type?:string}>|null  $schemaMeta
	 * @param   list<string>|null  $schemaTerminals
	 * @param   array<string, mixed>|null  $auth
	 * @param   string|null  $recordUrl
	 *
	 * @return array{donor:Donor,snapshot:?SchemaSnapshot,probe_error:?string}
	 */
	public function saveDonor(
		DonorRepository $repo,
		?Donor $donor,
		string $name,
		string $url,
		?string $listNode,
		bool $runProbe,
		?array $schemaTerminals = NULL,
		bool $rebuildSchema = false,
		?array $requestParams = NULL,
		?string $searchDefault = NULL,
		?array $schemaMeta = NULL,
		?string $search = NULL,
		string $schemaMerge = 'keep',
		?array $auth = NULL,
		?string $recordUrl = NULL,
		bool $replaceSchema = false,
	): array {
		$item = $donor ?? new Donor();
		$isNew = $donor === NULL;
		$item->name = $name;
		$item->url = $url;
		$item->parse_type = 'feed';
		$item->list_node = $listNode;

		if($requestParams !== NULL) {
			$item->setRequestParams($requestParams);
		}

		if($searchDefault !== NULL) {
			$item->search_default = $searchDefault !== ''? $searchDefault : NULL;
		}

		if($auth !== NULL) {
			$item->setAuth($auth);
		}

		if($recordUrl !== NULL) {
			$item->record_url = $recordUrl !== ''? $recordUrl : NULL;
		}

		if($schemaMeta !== NULL) {
			$item->setSchemaFields(
				$this->mergeSchemaMeta($item->getSchemaFields(), $schemaMeta, $replaceSchema),
			);
		}

		if($schemaTerminals !== NULL && !$runProbe && !$rebuildSchema) {
			$item->setSchemaFields(
				$this->schemaDiscovery->applyTerminals($item->getSchemaFields(), $schemaTerminals),
			);
		}

		if(!$runProbe && !$rebuildSchema) {
			$repo->saveEntity($item);

			return ['donor' => $item, 'snapshot' => NULL, 'probe_error' => NULL];
		}

		$terminals = $schemaTerminals ?? $this->schemaDiscovery->terminalPathsFromFields($item->getSchemaFields());

		if($rebuildSchema) {
			$item->setSchemaFields([]);
		}

		$result = $this->probeDonor($item, $isNew, $terminals, $search, $schemaMerge, $rebuildSchema);
		$repo->saveEntity($item);
		$this->brokenTagService->refreshForDonor($item);

		return $result;
	}

	/**
	 * @return array{donor:Donor,snapshot:?SchemaSnapshot,probe_error:?string}
	 */
	public function probeExisting(
		Donor $donor,
		?string $search = NULL,
		string $schemaMerge = 'keep',
	): array {
		$terminals = $this->schemaDiscovery->terminalPathsFromFields($donor->getSchemaFields());

		return $this->probeDonor($donor, false, $terminals, $search, $schemaMerge);
	}

	/**
	 * @param   list<array{path:string,alias?:string,data_type?:string}>  $schemaMeta
	 *
	 * @return list<array<string, mixed>>
	 */
	public function mergeSchemaMeta(array $fields, array $schemaMeta, bool $replace = false): array {
		$metaMap = [];

		foreach($schemaMeta as $row) {
			if(!is_array($row)) {
				continue;
			}

			$path = trim((string) ($row['path'] ?? ''));

			if($path !== '') {
				$metaMap[$path] = $row;
			}
		}

		$this->validateSchemaMeta($metaMap);

		$fieldMap = [];

		foreach($fields as $row) {
			if(!is_array($row)) {
				continue;
			}

			$path = trim((string) ($row['path'] ?? ''));

			if($path !== '') {
				$fieldMap[$path] = $row;
			}
		}

		if($replace) {
			foreach(array_keys($fieldMap) as $path) {
				if(!isset($metaMap[$path])) {
					unset($fieldMap[$path]);
				}
			}
		}

		foreach($metaMap as $path => $meta) {
			$current = $fieldMap[$path] ?? [
				'path'        => $path,
				'label'       => $path,
				'sample'      => NULL,
				'present'     => true,
				'role'        => DiscoveredField::ROLE_LEAF,
				'is_terminal' => false,
			];

			if(array_key_exists('alias', $meta)) {
				$alias = trim((string) $meta['alias']);
				$current['alias'] = $alias !== ''? $alias : NULL;
			}

			if(array_key_exists('data_type', $meta)) {
				$role = (string) ($current['role'] ?? DiscoveredField::ROLE_LEAF);
				$current['data_type'] = DiscoveredField::normalizeDataType(
					(string) $meta['data_type'],
					$role === DiscoveredField::ROLE_GROUP? DiscoveredField::ROLE_GROUP : DiscoveredField::ROLE_LEAF,
				);
			}

			if(array_key_exists('description', $meta)) {
				$current['description'] = trim((string) $meta['description']);
			}

			if(array_key_exists('role', $meta)) {
				$role = (string) $meta['role'];
				$current['role'] = $role === DiscoveredField::ROLE_GROUP
					? DiscoveredField::ROLE_GROUP
					: DiscoveredField::ROLE_LEAF;
			}

			if(array_key_exists('sample', $meta)) {
				$sample = trim((string) $meta['sample']);
				$current['sample'] = $sample !== ''? $sample : NULL;
			}

			if(array_key_exists('present', $meta)) {
				$current['present'] = !empty($meta['present']);
			}

			$fieldMap[$path] = $current;
		}

		$out = array_values($fieldMap);
		usort($out, static fn(array $a, array $b): int => strcmp((string) ($a['path'] ?? ''), (string) ($b['path'] ?? '')));

		return $out;
	}

	/**
	 * @param   list<string>  $terminalPaths
	 *
	 * @return array{donor:Donor,snapshot:?SchemaSnapshot,probe_error:?string}
	 */
	private function probeDonor(
		Donor $donor,
		bool $isFirstSave,
		array $terminalPaths = [],
		?string $search = NULL,
		string $schemaMerge = 'keep',
		bool $rebuildSchema = false,
	): array {
		$params = $donor->getRequestParams();
		$searchPhrase = $this->resolveSearchPhrase($donor, $search);
		$fetchUrl = $this->urlBuilder->buildUrl($donor->url, $params, $searchPhrase);
		$options = $this->moduleOptions();
		$prepared = $this->prepareFetch($donor, $fetchUrl, $options);
		$prepared['options']['fetch_url'] = $prepared['url'];
		$driver = DonorDriverRegistry::get($donor->parse_type);
		$probe = $driver->probe($prepared['url'], $prepared['options']);
		$donor->last_probed_at = new DateTimeImmutable();

		if(!$probe->isSuccess()) {
			$donor->last_probe_status = 'error';
			$donor->last_probe_error = $probe->error;

			if($isFirstSave || !$donor->hasSchema() || $rebuildSchema) {
				$donor->setSchemaFields([]);
			}

			return [
				'donor'       => $donor,
				'snapshot'    => NULL,
				'probe_error' => $probe->error,
			];
		}

		try {
			$previous = $rebuildSchema? NULL : $donor->getSchemaFields();
			$merge = in_array($schemaMerge, ['heuristic', 'keep'], true)? $schemaMerge : 'keep';
			$snapshot = $driver instanceof FeedDonorDriver
				? $driver->discoverSchema($probe, $donor->list_node, $terminalPaths, $previous, $merge)
				: $driver->discoverSchema($probe, $donor->list_node);

			$donor->last_probe_status = 'success';
			$donor->last_probe_error = NULL;
			$donor->setSchemaFields($snapshot->fieldsToArray());

			if($driver instanceof FeedDonorDriver) {
				$sample = $driver->extractFirstItemTree($probe, $donor->list_node);

				if($sample !== NULL) {
					$donor->setSampleRecord($sample);
				}

				$cardError = $this->mergeRecordCard($donor, $driver, $sample, $options);

				if($cardError !== NULL) {
					$donor->last_probe_status = 'error';
					$donor->last_probe_error = $cardError;

					return [
						'donor'       => $donor,
						'snapshot'    => $snapshot,
						'probe_error' => $cardError,
					];
				}
			}

			return [
				'donor'       => $donor,
				'snapshot'    => $snapshot,
				'probe_error' => NULL,
			];
		} catch(\Throwable $e) {
			$donor->last_probe_status = 'error';
			$donor->last_probe_error = $e->getMessage();

			if($isFirstSave || !$donor->hasSchema() || $rebuildSchema) {
				$donor->setSchemaFields([]);
			}

			return [
				'donor'       => $donor,
				'snapshot'    => NULL,
				'probe_error' => $e->getMessage(),
			];
		}
	}

	/**
	 * Подмешивает поля карточки записи, не затирая поля списка.
	 *
	 * @param   array<string, mixed>|null  $listTree
	 * @param   array<string, mixed>       $options
	 */
	private function mergeRecordCard(Donor $donor, FeedDonorDriver $driver, ?array $listTree, array $options): ?string {
		$recordUrl = trim((string) ($donor->record_url ?? ''));

		if($recordUrl === '') {
			return NULL;
		}

		$key = '';

		if($this->urlBuilder->needsRecordKey($recordUrl)) {
			$key = $listTree !== NULL? $this->firstRecordKey($driver->flattenRecord($listTree)) : '';

			if($key === '') {
				return __('В списке не найден ключ для адреса карточки');
			}
		}

		$cardUrl = $this->urlBuilder->buildRecordUrl($recordUrl, $key);
		$prepared = $this->prepareFetch($donor, $cardUrl, $options);
		$card = $driver->probe($prepared['url'], $prepared['options']);

		if(!$card->isSuccess()) {
			return __('Карточка: ') . ($card->error ?? __('Ошибка опроса'));
		}

		$tree = $driver->treeFromRoot($card, $donor->list_node);

		if($tree === NULL) {
			return __('Карточка не разобрана');
		}

		$donor->setSchemaFields(
			$this->schemaDiscovery->addMissingLeaves($donor->getSchemaFields(), $driver->flattenRecord($tree)),
		);
		$donor->setSampleRecord($tree);

		return NULL;
	}

	/**
	 * @param   array<string, string>  $fields
	 */
	private function firstRecordKey(array $fields): string {
		$exact   = [];
		$numeric = [];
		$named   = [];

		foreach($fields as $path => $value) {
			$value = trim((string) $value);

			if($value === '' || str_contains($value, ', ')) {
				continue;
			}

			$path = (string) $path;
			$base = str_contains($path, '.')? substr($path, (int) strrpos($path, '.') + 1) : $path;
			$row  = [substr_count($path, '.'), $value];

			if($base === '@id' || $base === 'id') {
				$exact[] = $row;
			} elseif(str_ends_with($base, 'Id') && is_numeric($value)) {
				$numeric[] = $row;
			} elseif(str_ends_with($base, 'Id')) {
				$named[] = $row;
			}
		}

		foreach([$exact, $numeric, $named] as $bucket) {
			if($bucket === []) {
				continue;
			}

			usort($bucket, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

			return $bucket[0][1];
		}

		return '';
	}

	private function resolveSearchPhrase(Donor $donor, ?string $search): string {
		$params = $donor->getRequestParams();

		if(!$this->urlBuilder->needsSearchPhrase($params, $donor->url)) {
			return '';
		}

		$phrase = trim((string) ($search ?? ''));

		if($phrase === '') {
			$phrase = trim((string) ($donor->search_default ?? ''));
		}

		if($phrase === '') {
			throw new RuntimeException(__('Укажите поисковую фразу для параметров с {search}'));
		}

		return $phrase;
	}

	/**
	 * @param   array<string, array<string, mixed>>  $metaMap
	 */
	private function validateSchemaMeta(array $metaMap): void {
		$aliases = [];

		foreach($metaMap as $path => $row) {
			if(!array_key_exists('alias', $row)) {
				continue;
			}

			$alias = trim((string) $row['alias']);

			if($alias === '') {
				continue;
			}

			if(!DiscoveredField::isValidAlias($alias)) {
				throw new RuntimeException(
					__('Некорректный alias «') . $alias . __('» для поля «') . $path . '»',
				);
			}

			if(isset($aliases[$alias])) {
				throw new RuntimeException(
					__('Alias «') . $alias . __('» уже используется для поля «') . $aliases[$alias] . '»',
				);
			}

			$aliases[$alias] = $path;
		}

		foreach($metaMap as $path => $row) {
			if(!array_key_exists('data_type', $row)) {
				continue;
			}

			$type = DiscoveredField::normalizeDataType((string) $row['data_type']);

			if(!in_array($type, DiscoveredField::DATA_TYPES, true)) {
				throw new RuntimeException(
					__('Некорректный тип данных «') . (string) $row['data_type'] . __('» для поля «') . $path . '»',
				);
			}
		}
	}

	/**
	 * Адрес и заголовки с учётом авторизации донора.
	 *
	 * @param   array<string, mixed>  $options
	 *
	 * @return array{url:string,options:array<string, mixed>}
	 */
	public function prepareFetch(Donor $donor, string $url, array $options): array {
		return (new DonorRequestAuth())->apply($donor->getAuth(), $url, $options);
	}

	/**
	 * @return array{timeout_sec:int,max_bytes:int,max_items:int,user_agent:string}
	 */
	public function moduleOptions(): array {
		$config = DataManager::getConfig(ParserKitIdentity::code());
		$config = is_array($config)? $config : [];

		return [
			'timeout_sec' => max(1, (int) ($config['probe_timeout_sec'] ?? 30)),
			'max_bytes'   => max(1024, (int) ($config['probe_max_bytes'] ?? 2097152)),
			'max_items'   => max(1, (int) ($config['probe_max_items'] ?? 100)),
			'user_agent'  => trim((string) ($config['http_user_agent'] ?? 'DLE-ParserKit/210.1.0')),
		];
	}

}
