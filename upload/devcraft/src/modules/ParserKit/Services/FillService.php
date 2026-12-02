<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Support\DleDataService;
use DevCraft\Modules\ParserKit\Donor\DonorDriverRegistry;
use DevCraft\Modules\ParserKit\Donor\Feed\FeedDonorDriver;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Models\RequestSchema;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Repositories\FillTemplateRepository;
use DevCraft\Modules\ParserKit\Services\Dto\NewsDraft;
use DevCraft\Modules\ParserKit\Services\Dto\ProbeResult;
use DevCraft\Modules\ParserKit\Services\Dto\Record;
use RuntimeException;

/**
 * Заполнение формы новости из донора.
 */
final class FillService {

	public function __construct(
		private readonly DonorProbeCoordinator $coordinator = new DonorProbeCoordinator(),
		private readonly DonorUrlBuilder $urlBuilder = new DonorUrlBuilder(),
		private readonly TemplateMatcher $matcher = new TemplateMatcher(),
		private readonly FieldMapper $mapper = new FieldMapper(),
		private readonly RecordContextBuilder $contextBuilder = new RecordContextBuilder(),
	) {}

	/**
	 * @param   array<string, mixed>  $newsContext
	 *
	 * @return array{items:list<array{id:int,name:string}>,auto_id:?int}
	 */
	public function resolveTemplates(
		FillTemplateRepository $repo,
		int $donorId,
		array $newsContext,
		array $recordFields = [],
	): array {
		$event = (string) ($newsContext['event'] ?? 'addnews');
		$matched = $this->matcher->match(
			$repo->findActiveByDonor($donorId),
			$newsContext,
			$event,
			$recordFields,
		);

		$items = array_map(static fn(FillTemplate $t): array => [
			'id'   => $t->id(),
			'name' => $t->name,
		], $matched);

		$autoId = count($matched) === 1? $matched[0]->id() : NULL;

		return ['items' => $items, 'auto_id' => $autoId];
	}

	/**
	 * @return array{records:list<array<string, mixed>>,sample_tree:?array<string, mixed>}
	 */
	public function listRecords(
		Donor $donor,
		FillTemplate $template,
		?string $search = NULL,
		array $formFields = [],
		string $prefix = RequestSchema::PREFIX_QUERY,
	): array {
		$this->assertTemplateReady($donor, $template);
		$schema = $donor->schemaByPrefix($prefix !== ''? $prefix : RequestSchema::PREFIX_QUERY);

		if($schema === NULL) {
			throw new RuntimeException(__('Схема запроса не найдена'));
		}

		$probe = $this->fetchProbe($donor, $search, $formFields, $schema);

		if(!$probe->isSuccess()) {
			throw new RuntimeException((string) ($probe->error ?? __('Запрос не выполнен')));
		}

		$options = $this->coordinator->moduleOptions();
		$driver = DonorDriverRegistry::get($donor->parse_type);
		$fields = $schema->schemaFields();
		$keyPath = trim((string) ($schema->primary_key_path ?? ''));
		$listNode = $schema->isMany()? $schema->list_node : NULL;
		$records = $driver->listRecords(
			$probe,
			$fields,
			$keyPath,
			$listNode,
			$options['max_items'],
		);

		$sampleTree = $this->sampleFromList($records, $donor, $fields);

		if($sampleTree === NULL && $driver instanceof FeedDonorDriver) {
			$sampleTree = $driver->extractFirstItemTree($probe, $listNode);
		}

		return [
			'records'     => $this->presentList($records, $template, $donor, $fields),
			'sample_tree' => $sampleTree,
		];
	}

	/**
	 * Пример для превью: все строки списка под именем узла query.
	 * Карточка single из прошлого примера не затирается.
	 *
	 * @param   list<Record>                $records
	 *
	 * @return array<string, mixed>|null
	 */
	private function sampleFromList(array $records, Donor $donor, ?array $fieldRows = NULL): ?array {
		$schema = $fieldRows ?? $donor->getSchemaFields();
		$hasQuery = false;

		foreach($schema as $field) {
			if(is_array($field) && str_starts_with((string) ($field['path'] ?? ''), 'query.')) {
				$hasQuery = true;
				break;
			}
		}

		if(!$hasQuery) {
			return NULL;
		}

		$items = [];

		foreach($records as $record) {
			$tree = $this->contextBuilder->build($record->fields, $schema);
			$query = $tree['query'] ?? NULL;

			if(is_array($query) && array_is_list($query) && isset($query[0]) && is_array($query[0])) {
				$items[] = $query[0];
			} elseif(is_array($query) && $query !== [] && !array_is_list($query)) {
				$items[] = $query;
			}
		}

		if($items === []) {
			return NULL;
		}

		$sample = ['query' => $items];
		$querySchema = $donor->schemaByPrefix(RequestSchema::PREFIX_QUERY);
		$prev = $querySchema?->sampleTree();

		if(is_array($prev) && isset($prev['single']) && is_array($prev['single'])) {
			$sample['single'] = $prev['single'];
		}

		return $sample;
	}

	/**
	 * Пустое выражение не кладёт title. Успешный пустой текст — title равен "". Ошибка — title нет.
	 *
	 * @param   list<Record>  $records
	 *
	 * @return list<array<string, mixed>>
	 */
	private function presentList(array $records, FillTemplate $template, Donor $donor, ?array $fieldRows = NULL): array {
		$expr = trim($template->list_label_expr);
		$schema = $fieldRows ?? $donor->getSchemaFields();
		$out = [];

		foreach($records as $record) {
			$row = $record->toListArray();

			if($expr !== '') {
				$context = $this->contextBuilder->build($record->fields, $schema);
				[$value, $error] = $this->mapper->renderExpr($expr, $context);

				if($error === NULL) {
					$row['title'] = $value;
				}
			}

			$out[] = $row;
		}

		return $out;
	}

	public function fetchRecord(Donor $donor, FillTemplate $template, string $key, ?string $search = NULL, array $formFields = [], string $prefix = RequestSchema::PREFIX_QUERY): Record {
		$this->assertTemplateReady($donor, $template);
		$schema = $donor->schemaByPrefix($prefix !== ''? $prefix : RequestSchema::PREFIX_QUERY);

		if($schema === NULL) {
			throw new RuntimeException(__('Схема запроса не найдена'));
		}

		$probe = $this->fetchProbe($donor, $search, $formFields, $schema);
		$driver = DonorDriverRegistry::get($donor->parse_type);

		return $driver->fetchRecord(
			$probe,
			$schema->schemaFields(),
			trim((string) ($schema->primary_key_path ?? '')),
			$key,
			$schema->isMany()? $schema->list_node : NULL,
		);
	}

	/**
	 * @param   array<string, string>  $formSnapshot
	 */
	public function applyDraft(
		Donor $donor,
		FillTemplate $template,
		string $key,
		array $formSnapshot,
		bool $confirmOverwrite,
		?string $search = NULL,
		array $formFields = [],
		string $prefix = RequestSchema::PREFIX_QUERY,
	): NewsDraft {
		if($formFields === []) {
			$formFields = $formSnapshot;
		}

		$schema = $donor->schemaByPrefix($prefix !== ''? $prefix : RequestSchema::PREFIX_QUERY);
		$record = $this->fetchRecord($donor, $template, $key, $search, $formFields, $prefix);
		$schemaFields = $schema !== NULL? $schema->schemaFields() : $donor->getSchemaFields();
		$sample = $schema?->sampleTree();
		$twigContext = $sample !== NULL
			? $this->contextBuilder->buildFromNested($sample, $schemaFields)
			: $this->contextBuilder->build($record->fields, $schemaFields);

		return $this->mapper->apply($template, $twigContext, $formSnapshot, $confirmOverwrite);
	}

	/**
	 * @param   array<string, mixed>  $xfields
	 */
	private function isFileTarget(string $target, array $xfields): bool {
		if(!str_starts_with($target, 'xfields.')) {
			return false;
		}

		$meta = $xfields[substr($target, 8)] ?? NULL;

		if(!is_array($meta)) {
			return false;
		}

		$type = (string) ($meta['type'] ?? $meta['typefield'] ?? '');

		return in_array($type, ['image', 'imagegalery', 'file', 'video', 'audio'], true);
	}

	/**
	 * @param   list<string>          $parts
	 * @param   array<string, mixed>  $xfields
	 */
	private function joinParts(string $target, array $parts, array $xfields): string {
		$parts = array_values(array_filter($parts, static fn(string $part): bool => $part !== ''));

		if($parts === []) {
			return '';
		}

		if($target === 'category') {
			$ids = [];

			foreach($parts as $part) {
				foreach(explode(',', $part) as $id) {
					$id = trim($id);

					if($id !== '' && !in_array($id, $ids, true)) {
						$ids[] = $id;
					}
				}
			}

			return implode(',', $ids);
		}

		if($this->joinByLine($target, $xfields)) {
			return implode("\n", $parts);
		}

		$unique = [];

		foreach($parts as $part) {
			foreach(explode(',', $part) as $piece) {
				$piece = trim($piece);

				if($piece !== '' && !in_array($piece, $unique, true)) {
					$unique[] = $piece;
				}
			}
		}

		return implode(', ', $unique);
	}

	/**
	 * @param   array<string, mixed>  $xfields
	 */
	private function joinByLine(string $target, array $xfields): bool {
		if($target === 'short_story' || $target === 'full_story') {
			return true;
		}

		if(!str_starts_with($target, 'xfields.')) {
			return false;
		}

		$meta = $xfields[substr($target, 8)] ?? NULL;

		if(!is_array($meta)) {
			return false;
		}

		$type = (string) ($meta['type'] ?? $meta['typefield'] ?? '');

		return $type === 'textarea' || $type === 'htmljs';
	}

	/**
	 * Шаблон по каждой строке списка, склейка в одну новость. Карточка не открывается.
	 *
	 * @param   array<string, string>  $formSnapshot
	 * @param   array<string, string>  $formFields
	 */
	public function applyAll(
		Donor $donor,
		FillTemplate $template,
		array $formSnapshot,
		bool $confirmOverwrite,
		?string $search = NULL,
		array $formFields = [],
	): NewsDraft {
		if(!$donor->allow_all_records) {
			throw new RuntimeException(__('Донор не разрешает заполнение всеми записями'));
		}

		if($formFields === []) {
			$formFields = $formSnapshot;
		}

		$this->assertTemplateReady($donor, $template);
		$schema = $donor->schemaByPrefix(RequestSchema::PREFIX_QUERY);

		if($schema === NULL) {
			throw new RuntimeException(__('Схема запроса не найдена'));
		}

		$probe = $this->fetchProbe($donor, $search, $formFields, $schema);

		if(!$probe->isSuccess()) {
			throw new RuntimeException((string) ($probe->error ?? __('Запрос не выполнен')));
		}

		$options = $this->coordinator->moduleOptions();
		$driver = DonorDriverRegistry::get($donor->parse_type);
		$fields = $schema->schemaFields();
		$keyPath = trim((string) ($schema->primary_key_path ?? ''));
		$records = $driver->listRecords(
			$probe,
			$fields,
			$keyPath,
			$schema->list_node,
			$options['max_items'],
		);

		if($records === []) {
			throw new RuntimeException(__('Записей нет'));
		}

		try {
			$xfields = DleDataService::postXfields();
		} catch(\Throwable) {
			$xfields = [];
		}

		if(!is_array($xfields)) {
			$xfields = [];
		}

		$schemaFields = $fields;
		$buckets = [];
		$labels = [];

		foreach($records as $record) {
			$context = $this->contextBuilder->build($record->fields, $schemaFields);
			$one = $this->mapper->apply($template, $context, [], true);

			foreach($one->rows as $row) {
				$target = (string) ($row['target'] ?? '');

				if($target === '') {
					continue;
				}

				$labels[$target] = (string) ($row['label'] ?? $target);

				if($this->isFileTarget($target, $xfields)) {
					$buckets[$target]['file'] = true;

					continue;
				}

				if(($row['status'] ?? '') === 'error') {
					$buckets[$target]['error'] = (string) ($row['detail'] ?? '');

					continue;
				}

				$proposed = trim((string) ($row['proposed'] ?? ''));

				if($proposed === '') {
					continue;
				}

				$buckets[$target]['parts'][] = $proposed;
			}
		}

		$draft = [];
		$rows = [];
		$conflicts = false;

		foreach($buckets as $target => $bag) {
			$label = $labels[$target] ?? $target;

			if(!empty($bag['file'])) {
				$rows[] = [
					'target'   => $target,
					'label'    => $label,
					'status'   => 'error',
					'proposed' => '',
					'detail'   => __('Для «Все записи» файл пропускается'),
					'file'     => false,
				];

				continue;
			}

			if(isset($bag['error']) && empty($bag['parts'])) {
				$rows[] = [
					'target'   => $target,
					'label'    => $label,
					'status'   => 'error',
					'proposed' => '',
					'detail'   => (string) $bag['error'],
					'file'     => false,
				];

				continue;
			}

			$joined = $this->joinParts($target, $bag['parts'] ?? [], $xfields);
			$current = trim((string) ($formSnapshot[$target] ?? ''));
			$status = FieldMapper::classify($current, $joined, NULL, false);

			if($confirmOverwrite && $status === 'conflict') {
				$status = 'written';
			}

			if($status === 'conflict') {
				$conflicts = true;
			}

			if($status === 'written') {
				$draft[$target] = $joined;
			}

			$rows[] = [
				'target'   => $target,
				'label'    => $label,
				'status'   => $status,
				'proposed' => $joined,
				'detail'   => '',
				'file'     => false,
			];
		}

		return new NewsDraft(
			fields                 : $draft,
			warnings               : [],
			needs_overwrite_confirm: $conflicts && !$confirmOverwrite,
			rows                   : $rows,
		);
	}

	/**
	 * @return array{ok:bool,value:string,error:string}
	 */
	public function storeRemoteFile(string $target, string $value): array {
		return (new RemoteFileIngest())->storeField($target, $value, $this->coordinator->moduleOptions());
	}

	/**
	 * @return list<array{id:int,name:string,needs_search:bool,search_default:?string,search_source:string,search_label:string}>
	 */
	public function activeDonors(DonorRepository $repo): array {
		return array_map(function(Donor $d): array {
			$query = $d->schemaByPrefix(RequestSchema::PREFIX_QUERY);
			$source = NewsFormFieldCatalog::normalizeSearchSource($query?->search_source ?? 'title');
			$schemas = [];

			foreach($d->requestSchemas as $schema) {
				$schemas[] = [
					'prefix'               => $schema->prefix,
					'title'                => $schema->title !== ''? $schema->title : $schema->prefix,
					'search_schema_prefix' => $schema->search_schema_prefix,
					'search_source'        => $schema->search_source,
					'many'                 => $schema->isMany(),
				];
			}

			$params = $query?->requestParams() ?? [];
			$endpoint = (string) ($query?->endpoint ?? '');

			return [
				'id'              => $d->id(),
				'name'            => $d->name,
				'needs_search'    => $this->urlBuilder->needsSearchPhrase($params, $d->url . $endpoint),
				'search_default'  => $query?->search_default,
				'search_source'   => $source,
				'search_label'    => NewsFormFieldCatalog::label($source),
				'allow_all_records' => $d->allow_all_records,
				'schemas'         => $schemas,
			];
		}, $repo->findActiveWithSchema());
	}

	private function fetchProbe(Donor $donor, ?string $search, array $formFields = [], ?RequestSchema $schema = NULL): ProbeResult {
		if($schema === NULL) {
			throw new RuntimeException(__('Схема запроса не найдена'));
		}

		$phrase = trim((string) ($search ?? ''));

		if($phrase === '') {
			$phrase = trim((string) ($schema->search_default ?? ''));
		}

		return $this->coordinator->fetchSchema($donor, $schema, $phrase, $formFields)['probe'];
	}

	private function assertTemplateReady(Donor $donor, FillTemplate $template): void {
		$query = $donor->schemaByPrefix(RequestSchema::PREFIX_QUERY);

		if($query === NULL) {
			throw new RuntimeException(__('У донора нет схемы запроса списка'));
		}

		if(!$donor->active || !$template->active) {
			throw new RuntimeException(__('Донор или шаблон отключены'));
		}
	}

	/**
	 * @return list<string>
	 */
	private function presentPaths(Donor $donor): array {
		$paths = [];

		foreach($donor->getSchemaFields() as $field) {
			if(!empty($field['present']) && ($field['path'] ?? '') !== '') {
				$paths[] = (string) $field['path'];
			}
		}

		return $paths;
	}

}
